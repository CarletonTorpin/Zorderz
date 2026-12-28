<?php
/**
 * ZANA_Style_Memory — how a person writes, learned from how they change the drafts written for them.
 *
 * What is kept, for each person (user meta; nobody else's chat ever reads it):
 *   - EVENTS (zana_style_events): the last 30 edits (a draft before and after the person changed it: with Edit on its
 *     card in the chat, or in another app's own card) and the short corrections they typed about a draft ("shorter",
 *     "never say X"). Plain text, at most 2,500 characters each.
 *   - HABITS BEING WATCHED (zana_style_watching): a preference an edit showed, for one kind of draft and one audience,
 *     with the times it was shown and gone against. Never in any instructions. Forgotten after 90 days unseen.
 *   - RULES (zana_style_rules): at most 24 one-sentence rules, each for one audience (customer, staff, vendor,
 *     official, or all). A "learned" rule was earned; an "added" rule is the person's own, comes first and only they
 *     remove it. A rule is general by construction: one that holds an e-mail address, a link, a number of three or
 *     more digits or a customer's detail is refused.
 *
 * A RULE IS EARNED. learn() asks the Ai router once (role `extract`, a schema'd answer) which preferences each new edit
 * shows or goes against: a rule, a habit being watched, or a new habit. The code counts, never the model. A habit
 * becomes a rule after MIN_TIMES separate edits on MIN_DAYS different days (the site's own days), for the same kind of
 * draft and the same audience, while the list has room. A learned rule goes only when it was gone against as often. One
 * earned in one kind of draft applies to that kind (kind_note(), for_email()); a person's own rule, and a rule with no
 * kind on record, applies everywhere.
 *
 * The router codes customer details before anything leaves; a habit that comes back holding a code is refused. A failed
 * call, a refusal or an answer of the wrong shape changes nothing, and the pass is tried again later. The pass is
 * background work: it counts against the site's month, never against the person's daily allowance.
 *
 * The chat's instructions get the rules as "HOW <NAME> WRITES" (prompt_block()), right after "About you"; the rule
 * "audience and tone" (ZANA_Answer_Rules) says how they are applied. Other apps read them through writing.voice_for
 * (ZANA_Writing_Voice).
 *
 * WHO: every staff account: an administrator, or an account the capability registry puts on `staff` or `admin`. Never a
 * viewer, the shared device or an account in Privacy View. The setting `zana_style_learning` ('0') turns it off for
 * everyone (Zorderz → Settings). Core: on.
 *
 * ANOTHER APP'S DRAFT: filter `zana_style_app_edit` ( null, $uid, { app, before, after } ) → 'recorded' | 'same' |
 * 'empty' | 'off' | 'denied'. One edit the signed-in person made, handed over inside that app's own request
 * (APP_REQUESTS; the filter `zana_style_app_requests` adds to it). The app takes its customer's details out first. It
 * is kept as an e-mail edit and learned from ten minutes later, never inside the request.
 *
 * REST, under ZDZ_REST_NS, signed in, with the chat, and only for a person enabled_for() says yes to:
 *   GET    {ns}/analytics/style             { rules: [ { id, audience, label, rule, source } ], edits, audiences,
 *                                             watching, min_times, min_days }
 *   POST   {ns}/analytics/style/edit        { kind, before, after } → { recorded, learn, rules }
 *   POST   {ns}/analytics/style/draft       { card, session_id, body } → { body }   (a held direct message's new words)
 *   POST   {ns}/analytics/style/rule        { audience, rule } → { rule }
 *   DELETE {ns}/analytics/style/rule/<id>   { deleted }
 *   DELETE {ns}/analytics/style             { cleared }
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Style_Memory {

	const META_EVENTS  = 'zana_style_events';
	const META_RULES   = 'zana_style_rules';
	const META_LEARNED = 'zana_style_learned_at';
	const META_WATCH   = 'zana_style_watching';
	const OPTION       = 'zana_style_learning';   // '0' turns learning off for everyone
	const HOOK         = 'zana_style_learn';
	const MAX_EVENTS   = 30;
	const MAX_TEXT     = 2500;
	const MAX_RULES    = 24;
	const MAX_LEARNED  = 20;
	const MAX_RULE     = 200;
	const MIN_RULE     = 8;
	const MIN_TIMES    = 3;     // a habit becomes a rule after this many separate edits …
	const MIN_DAYS     = 3;     // … on this many different days
	const MAX_WATCH    = 40;    // habits watched at once
	const WATCH_DAYS   = 90;    // a habit not seen again in this many days is forgotten
	const MAX_EV       = 20;    // times kept for one habit or rule
	const PASS_EVENTS  = 12;    // examples one pass reads; the rest wait for the next
	const NEW_PER_EDIT = 3;     // new habits one example may start
	const LEARN_DELAY  = 15;    // seconds before a pass after a typed correction …
	const APP_LEARN_DELAY = 600; // … and after an edit in another app: one pass for a run of e-mails
	const ROLE         = 'extract';   // the router role of the learning call; which model answers is the business's setting
	const DEADLINE_S   = 50;
	const AUDIENCES    = array( 'all', 'customer', 'staff', 'vendor', 'official' );
	const KINDS        = array( 'email', 'dm', 'post', 'text' );
	const CODE_OPEN    = '⟦';        // the brackets the Ai router writes a customer's detail in (ZDZ_Core_LLM::OPEN / CLOSE)
	const CODE_CLOSE   = '⟧';

	/** The requests an edit may come from, by app: that app's own admin-ajax hooks (the person's press there). */
	const APP_REQUESTS = array(
		'leads'            => array( 'wp_ajax_zl_send_lead_email', 'wp_ajax_zl_log_email' ),
		'estimate-creator' => array( 'wp_ajax_zest_reach_send', 'wp_ajax_zest_reach_settle' ),
	);

	/** Tests hand in the router: callable( string $role, array $request, array $ctx ) => array|WP_Error. */
	public static $ask = null;

	/** Tests set the clock: callable() => int. */
	public static $now = null;

	/** Tests see a pass being scheduled: callable( int $uid, int $delay ). */
	public static $scheduler = null;

	/** Tests say which hook is running: callable( string $hook ) => bool. */
	public static $doing = null;

	/** Tests set the site's time zone: a DateTimeZone. */
	public static $zone = null;

	public static function boot(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( self::HOOK, array( __CLASS__, 'cron_learn' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'render_setting_row' ) );
		add_filter( 'zana_style_app_edit', array( __CLASS__, 'f_app_edit' ), 10, 3 );
	}

	private static function now(): int {
		return is_callable( self::$now ) ? (int) call_user_func( self::$now ) : time();
	}

	/* ─────────────────────────── who ─────────────────────────── */

	public static function on(): bool {
		return '0' !== (string) ( function_exists( 'get_option' ) ? get_option( self::OPTION, '1' ) : '1' );
	}

	/** A staff account on its own sign-in: never a viewer, the shared device or an account in Privacy View. */
	public static function enabled_for( int $uid ): bool {
		if ( class_exists( 'ZANA_Agg_Lane' ) && ZANA_Agg_Lane::floor( $uid ) ) {
			return false;   // totals only: nothing is learned from it, and nothing learned is read for it
		}
		if ( $uid <= 0 || ! self::on() ) {
			return false;
		}
		if ( class_exists( 'ZANA_LLM_Client' ) && ZANA_LLM_Client::is_shared_device( $uid ) ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) {
			return false;
		}
		if ( function_exists( 'user_can' ) && user_can( $uid, 'manage_options' ) ) {
			return true;
		}
		return class_exists( 'ZDZ_Capabilities' ) && in_array( ZDZ_Capabilities::tier_of( $uid ), array( 'staff', 'admin' ), true );
	}

	public static function audience_label( string $a ): string {
		$labels = array(
			'all'      => __( 'All drafts', 'zorderz' ),
			'customer' => __( 'Customers and leads', 'zorderz' ),
			'staff'    => __( 'Staff', 'zorderz' ),
			'vendor'   => __( 'Vendors and partners', 'zorderz' ),
			'official' => __( 'Authorities, insurers, banks, and lawyers', 'zorderz' ),
		);
		return $labels[ $a ] ?? $labels['all'];
	}

	/* ─────────────────────────── storage ─────────────────────────── */

	public static function events( int $uid ): array {
		$e = get_user_meta( $uid, self::META_EVENTS, true );
		return is_array( $e ) ? array_values( array_filter( $e, 'is_array' ) ) : array();
	}

	public static function rules( int $uid ): array {
		$r   = get_user_meta( $uid, self::META_RULES, true );
		$out = array();
		foreach ( is_array( $r ) ? $r : array() as $row ) {
			if ( is_array( $row ) && is_string( $row['rule'] ?? null ) && '' !== $row['rule'] && in_array( $row['audience'] ?? '', self::AUDIENCES, true ) ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	private static function save_events( int $uid, array $events ): void {
		update_user_meta( $uid, self::META_EVENTS, array_slice( array_values( $events ), -self::MAX_EVENTS ) );
	}

	private static function save_rules( int $uid, array $rules ): void {
		update_user_meta( $uid, self::META_RULES, array_slice( array_values( $rules ), 0, self::MAX_RULES ) );
	}

	/** Plain text: tags out, entities decoded, spaces tidied, at most MAX_TEXT characters. */
	public static function plain( string $s ): string {
		$s = (string) preg_replace( '/<br\s*\/?>/i', "\n", $s );
		$s = (string) preg_replace( '/<\/(p|div|li)>/i', "\n", $s );
		$s = html_entity_decode( wp_strip_all_tags( $s ), ENT_QUOTES, 'UTF-8' );
		$s = (string) preg_replace( "/[ \t\x{00A0}]+/u", ' ', $s );
		$s = (string) preg_replace( "/ *\n */", "\n", $s );
		$s = (string) preg_replace( "/\n{3,}/", "\n\n", trim( $s ) );
		return mb_substr( $s, 0, self::MAX_TEXT );
	}

	private static function squash( string $s ): string {
		return strtolower( (string) preg_replace( '/\s+/', ' ', trim( $s ) ) );
	}

	/** One preference, however it is punctuated or cased ("Sign with my first name only." = "sign with my first name only"). */
	public static function rule_key( string $s ): string {
		$s = (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', ' ', mb_strtolower( $s ) );
		return trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
	}

	/* ─────────────────────────── recording ─────────────────────────── */

	/**
	 * A draft before and after the person changed it. 'recorded' | 'off' | 'same' | 'empty'. $app: the app whose draft it
	 * was, '' for the chat's own.
	 */
	public static function record_edit( int $uid, string $kind, string $before, string $after, string $app = '' ): string {
		if ( ! self::enabled_for( $uid ) ) {
			return 'off';
		}
		$kind   = in_array( $kind, self::KINDS, true ) ? $kind : 'text';
		$before = self::plain( $before );
		$after  = self::plain( $after );
		if ( '' === $before || '' === $after ) {
			return 'empty';
		}
		if ( self::squash( $before ) === self::squash( $after ) ) {
			return 'same';
		}
		$events   = self::events( $uid );
		$events[] = array( 't' => self::now(), 'type' => 'edit', 'kind' => $kind, 'before' => $before, 'after' => $after ) + ( '' !== $app ? array( 'src' => sanitize_key( $app ) ) : array() );
		self::save_events( $uid, $events );
		return 'recorded';
	}

	/* ─────────────────────────── another app's draft ─────────────────────────── */

	/**
	 * Filter zana_style_app_edit( null, $uid, { app, before, after } ): one edit the signed-in person made to a draft in
	 * another app, handed over while that app handles their own press. Learned from later, never inside the request.
	 *
	 * @return string|mixed 'recorded' | 'same' | 'empty' | 'off' | 'denied'; an answer already given is left as it is
	 */
	public static function f_app_edit( $prev, $uid = 0, $edit = array() ) {
		if ( null !== $prev ) {
			return $prev;
		}
		$uid  = (int) $uid;
		$edit = is_array( $edit ) ? $edit : array();
		$app  = is_string( $edit['app'] ?? null ) ? $edit['app'] : '';
		if ( $uid <= 0 || ! function_exists( 'get_current_user_id' ) || (int) get_current_user_id() !== $uid || ! self::app_press( $app ) ) {
			return 'denied';
		}
		if ( ! self::enabled_for( $uid ) ) {
			return 'off';
		}
		$before = is_string( $edit['before'] ?? null ) ? $edit['before'] : '';
		$after  = is_string( $edit['after'] ?? null ) ? $edit['after'] : '';
		$res    = self::record_edit( $uid, 'email', $before, $after, $app );
		if ( 'recorded' === $res ) {
			self::schedule( $uid, self::APP_LEARN_DELAY );
		}
		return $res;
	}

	/** The requests an edit may come from, by app. Only signed-in admin-ajax hooks count, whatever a filter adds. */
	public static function app_requests(): array {
		$map = self::APP_REQUESTS;
		if ( function_exists( 'apply_filters' ) ) {
			$f   = apply_filters( 'zana_style_app_requests', $map );
			$map = is_array( $f ) ? $f : $map;
		}
		$out = array();
		foreach ( $map as $app => $hooks ) {
			foreach ( (array) $hooks as $h ) {
				if ( is_string( $h ) && preg_match( '/^wp_ajax_(?!nopriv_)[a-z0-9_]{1,100}$/D', $h ) ) {
					$out[ (string) $app ][] = $h;
				}
			}
		}
		return $out;
	}

	/** Is one of this app's own requests being handled right now (and not the end of it)? */
	public static function app_press( string $app ): bool {
		$hooks = '' !== $app ? ( self::app_requests()[ $app ] ?? array() ) : array();
		$doing = is_callable( self::$doing ) ? self::$doing : ( function_exists( 'doing_action' ) ? 'doing_action' : null );
		if ( ! $hooks || null === $doing || call_user_func( $doing, 'shutdown' ) ) {
			return false;
		}
		foreach ( $hooks as $h ) {
			if ( call_user_func( $doing, $h ) ) {
				return true;
			}
		}
		return false;
	}

	/* ─────────────────────────── corrections typed in the chat ─────────────────────────── */

	/**
	 * A correction the person typed about a draft ("shorter", "drop the exclamation marks"). A bare go-ahead teaches
	 * nothing and a long message is a new request, so neither is kept. 'recorded' | 'off' | 'skipped'.
	 */
	public static function record_instruction( int $uid, string $text, string $kind = 'email' ): string {
		if ( ! self::enabled_for( $uid ) ) {
			return 'off';
		}
		$text = self::plain( $text );
		$len  = mb_strlen( $text );
		if ( $len < 4 || $len > 400 || preg_match( '/^\s*(ok(ay)?|yes|yep|sure|send( it)?|looks good|perfect|great|thanks?( you)?|go( ahead)?)[\s.!]*$/i', $text ) ) {
			return 'skipped';
		}
		$events   = self::events( $uid );
		$events[] = array( 't' => self::now(), 'type' => 'instruction', 'kind' => in_array( $kind, self::KINDS, true ) ? $kind : 'text', 'text' => $text );
		self::save_events( $uid, $events );
		self::schedule( $uid );
		return 'recorded';
	}

	/**
	 * The chat's turn: when this message corrects the draft the last answer showed (an email, a direct message or a
	 * channel post), it is kept as how this person writes. Never throws; a turn is never held up by it.
	 */
	public static function note_correction( int $uid, string $message, array $history ): string {
		try {
			if ( ! self::enabled_for( $uid ) || ! $history ) {
				return 'off';
			}
			if ( class_exists( 'ZANA_Email_Turn' ) && ZANA_Email_Turn::is_draft_followup( $message, $history ) ) {
				return self::record_instruction( $uid, $message, 'email' );
			}
			$kind = self::edits_message_draft( $message, $history );
			return '' !== $kind ? self::record_instruction( $uid, $message, $kind ) : 'skipped';
		} catch ( \Throwable $e ) {
			error_log( 'ZANA_Style_Memory: a correction could not be kept (' . get_class( $e ) . ').' );
			return 'skipped';
		}
	}

	/**
	 * Does this message change the direct message or channel post the newest answer drafted? 'dm', 'post' or ''.
	 * Only the answer just before it counts. A question about figures, or a hand-over to another app's action, is not
	 * an edit; an edit verb, or a word for the draft itself, is.
	 */
	public static function edits_message_draft( string $message, array $history ): string {
		$kind = '';
		for ( $i = count( $history ) - 1; $i >= 0; $i-- ) {
			if ( 'assistant' !== ( $history[ $i ]['role'] ?? '' ) ) {
				continue;
			}
			$prev = (string) ( $history[ $i ]['content'] ?? '' );
			if ( false !== strpos( $prev, '[ZANA_DM_DRAFT:' ) ) {
				$kind = 'dm';
			} elseif ( false !== strpos( $prev, '[ZANA_POST_DRAFT:' ) ) {
				$kind = 'post';
			}
			break;
		}
		if ( '' === $kind ) {
			return '';
		}
		$q = strtolower( trim( $message ) );
		if ( preg_match( '/\b(revenue|profit|margin|how\s+many|how\s+much|count|counts|number\s+of|totals?|average|avg|figures?|report|breakdown|per\s+month|this\s+month|last\s+month|this\s+year|last\s+year|ytd|quarter|commissions?|pricing|priced)\b/', $q ) || false !== strpos( $q, '$' ) ) {
			return '';
		}
		if ( preg_match( '/\b(schedule|book|appointment|reschedule|create\s+(?:an?\s+)?(?:estimate|invoice|lead)|send\s+(?:the\s+)?estimate|estimate\s+#?\d|invoice\s+#?\d|commission)\b/', $q ) ) {
			return '';
		}
		$edit = (bool) preg_match( '/\b(remove|delete|take\s+out|drop|leave\s+out|change|replace|swap|reword|rephrase|rewrite|revise|edit|adjust|tweak|fix|shorten|shorter|tighten|lengthen|longer|expand|start(?:\s+it)?\s+with|begin(?:\s+it)?\s+with|open\s+with|end(?:\s+it)?\s+with|add|append|include|also\s+(?:say|add|mention)|mention|sign\s+it|sign[\s-]?off|signature|make\s+it|instead|actually|capitalize|rename|no\s+(?:thanks?|signature|sign[\s-]?off)|never\s+say|too\s+(?:long|short|wordy|formal|casual|stiff|pushy))\b/', $q );
		$refs = (bool) preg_match( '/\b(message|msg|dm|note|draft|post|text|wording|greeting|tone|sign[\s-]?off|signature)\b/', $q );
		return ( $edit || $refs ) ? $kind : '';
	}

	/** The pass runs a moment later, once, however many events arrive meanwhile. */
	public static function schedule( int $uid, int $delay = self::LEARN_DELAY ): void {
		if ( is_callable( self::$scheduler ) ) {
			call_user_func( self::$scheduler, $uid, $delay );
			return;
		}
		if ( ! function_exists( 'wp_schedule_single_event' ) || ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		$args = array( $uid );
		if ( ! wp_next_scheduled( self::HOOK, $args ) ) {
			wp_schedule_single_event( time() + max( self::LEARN_DELAY, $delay ), self::HOOK, $args );
		}
	}

	/* ─────────────────────────── learning ─────────────────────────── */

	public static function cron_learn( $uid ): void {
		try {
			self::learn( (int) $uid );
		} catch ( \Throwable $e ) {
			error_log( 'ZANA_Style_Memory: the scheduled pass failed (' . get_class( $e ) . ').' );
		}
	}

	/** What the learning call must answer with: for each example, the ids it shows or goes against, and new habits. */
	public static function schema(): array {
		$ids = array( 'type' => 'array', 'items' => array( 'type' => 'string' ) );
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'examples' ),
			'properties'           => array(
				'examples' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'n', 'shows', 'against', 'new' ),
						'properties'           => array(
							'n'       => array( 'type' => 'integer' ),
							'shows'   => $ids,
							'against' => $ids,
							'new'     => array(
								'type'  => 'array',
								'items' => array(
									'type'                 => 'object',
									'additionalProperties' => false,
									'required'             => array( 'audience', 'rule' ),
									'properties'           => array(
										'audience' => array( 'type' => 'string', 'enum' => self::AUDIENCES ),
										'rule'     => array( 'type' => 'string' ),
									),
								),
							),
						),
					),
				),
			),
		);
	}

	/** The fixed words of the learning call. No person, business or example of either in them. */
	public static function instructions(): string {
		return 'You help keep a list of writing rules for one person, learned from how that person edits the drafts an assistant '
			. 'writes for them and from the corrections they type. A rule is saved only after the SAME preference has shown up '
			. 'again and again, so your job here is only to say, for each new example, which style preferences it shows. A '
			. 'preference is about style: tone, length, greeting, sign-off, word choice, structure, punctuation, what to leave '
			. 'out. It is general: it never names a customer or any other person, a place, an address, a phone, an email, an '
			. 'amount, a document number or a date, and it never carries the code of a private detail. A corrected fact, '
			. "name, date or one-off content is not a preference: such an example shows nothing.\n"
			. 'For each example: list the ids of the current rules (R1, R2 …) and habits being watched (C1, C2 …) it shows: the '
			. 'same preference, for the same kind of draft and the same audience (customer: customers and leads; staff: employees '
			. 'and teammates; vendor: suppliers and partners; official: authorities, insurers, banks, lawyers; all). Write a new '
			. 'habit (ONE sentence in the imperative, with its audience) only when none fits. List the ids of rules or habits the '
			. "example goes against. Never write a habit that repeats or contradicts the person's own rules.\n"
			. "Answer with one entry per example; n is the example's number.";
	}

	/** The lists and the new examples, as the one message of the learning call. */
	public static function examples_text( array $learned, array $watch, array $added, array $fresh ): string {
		$have = '';
		foreach ( array_values( $learned ) as $i => $r ) {
			$k     = (string) ( $r['kind'] ?? '' );
			$have .= '- R' . ( $i + 1 ) . ' [' . $r['audience'] . ( in_array( $k, array( 'email', 'dm', 'post' ), true ) ? ', ' . $k . ' drafts' : '' ) . '] ' . $r['rule'] . "\n";
		}
		$hab = '';
		foreach ( array_values( $watch ) as $i => $c ) {
			$hab .= '- C' . ( $i + 1 ) . ' [' . $c['audience'] . ', ' . $c['kind'] . ' drafts] ' . $c['rule'] . ' (seen ' . count( $c['ev'] ) . " times)\n";
		}
		$own = '';
		foreach ( $added as $r ) {
			$own .= '- [' . $r['audience'] . '] ' . $r['rule'] . "\n";
		}
		$ex = '';
		foreach ( array_values( $fresh ) as $i => $e ) {
			$kind = in_array( $e['kind'] ?? '', self::KINDS, true ) ? $e['kind'] : 'text';
			if ( 'edit' === ( $e['type'] ?? '' ) ) {
				$ex .= "\nEXAMPLE " . ( $i + 1 ) . ' (' . $kind . " draft, edited)\nBEFORE:\n" . mb_substr( (string) ( $e['before'] ?? '' ), 0, 1200 ) . "\nAFTER:\n" . mb_substr( (string) ( $e['after'] ?? '' ), 0, 1200 ) . "\n";
			} else {
				$ex .= "\nEXAMPLE " . ( $i + 1 ) . ' (' . $kind . " draft, correction they typed)\n" . mb_substr( (string) ( $e['text'] ?? '' ), 0, 400 ) . "\n";
			}
		}
		return "CURRENT RULES:\n" . ( '' !== $have ? $have : "(none yet)\n" )
			. "\nHABITS BEING WATCHED:\n" . ( '' !== $hab ? $hab : "(none yet)\n" )
			. "\nTHE PERSON'S OWN RULES (kept as they are):\n" . ( '' !== $own ? $own : "(none)\n" )
			. "\nNEW EXAMPLES:" . $ex;
	}

	/**
	 * Count the preferences the edits since the last pass show. One router call. Returns a short outcome: 'off' |
	 * 'nothing new' | 'call failed' | 'unreadable answer' | 'learned N, dropped N, watching N'. Anything that does not
	 * start with 'learned' changed nothing.
	 */
	public static function learn( int $uid ): string {
		if ( ! self::enabled_for( $uid ) ) {
			return 'off';
		}
		$since = (int) get_user_meta( $uid, self::META_LEARNED, true );
		$fresh = array_values( array_filter( self::events( $uid ), static function ( $e ) use ( $since ) {
			return (int) ( $e['t'] ?? 0 ) > $since;
		} ) );
		if ( ! $fresh ) {
			return 'nothing new';
		}
		$more = count( $fresh ) > self::PASS_EVENTS;
		if ( $more ) {   // the oldest first, whole seconds at a time; the rest wait for the next pass
			$cut   = (int) ( $fresh[ self::PASS_EVENTS - 1 ]['t'] ?? 0 );
			$fresh = array_values( array_filter( $fresh, static function ( $e ) use ( $cut ) {
				return (int) ( $e['t'] ?? 0 ) <= $cut;
			} ) );
		}
		$rules   = self::rules( $uid );
		$added   = array_values( array_filter( $rules, static function ( $r ) { return 'added' === ( $r['source'] ?? '' ); } ) );
		$learned = array_values( array_filter( $rules, static function ( $r ) { return 'added' !== ( $r['source'] ?? '' ); } ) );
		$watch   = self::watching( $uid );

		$request = array(
			'system'      => self::instructions(),
			'messages'    => array( array( 'role' => 'user', 'content' => self::examples_text( $learned, $watch, $added, $fresh ) ) ),
			'json_schema' => self::schema(),
			'max_output'  => 1500,
		);
		// background work (user_id 0): learning never uses up a person's day
		$ctx = array( 'caller' => class_exists( 'ZANA_LLM_Client' ) ? ZANA_LLM_Client::CALLER : 'sales-analytics', 'user_id' => 0, 'deadline' => time() + self::DEADLINE_S );
		try {
			if ( is_callable( self::$ask ) ) {
				$res = call_user_func( self::$ask, self::ROLE, $request, $ctx );
			} elseif ( class_exists( 'ZDZ_Core_LLM' ) ) {
				$res = ZDZ_Core_LLM::ask( self::ROLE, $request, $ctx );
			} else {
				return 'call failed';
			}
		} catch ( \Throwable $e ) {
			error_log( 'ZANA_Style_Memory: the learning call threw (' . get_class( $e ) . ').' );
			return 'call failed';
		}
		if ( is_wp_error( $res ) || ! is_array( $res ) ) {
			return 'call failed';
		}
		$json = $res['json'] ?? null;
		if ( ! is_array( $json ) || ! isset( $json['examples'] ) || ! is_array( $json['examples'] ) ) {
			return 'unreadable answer';
		}

		list( $learned, $watch ) = self::count_examples( $json['examples'], $fresh, $learned, $watch, $added );
		list( $learned, $watch, $promoted, $dropped ) = self::settle( $learned, $watch, count( $added ) );

		self::save_watching( $uid, $watch );
		self::save_rules( $uid, array_merge( $added, array_slice( $learned, 0, max( 0, self::MAX_RULES - count( $added ) ) ) ) );
		$last = 0;
		foreach ( $fresh as $e ) {
			$last = max( $last, (int) ( $e['t'] ?? 0 ) );
		}
		update_user_meta( $uid, self::META_LEARNED, $last );
		if ( $more ) {
			self::schedule( $uid );
		}
		return 'learned ' . $promoted . ', dropped ' . $dropped . ', watching ' . count( self::watching( $uid ) );
	}

	/**
	 * The model's reading of the examples, counted. Each example is one instance, at its own time; a rule or a habit is
	 * credited only with an example of its own kind of draft, and an id the model made up counts for nothing.
	 *
	 * @return array{0:array,1:array} the learned rules and the watched habits, with their times
	 */
	private static function count_examples( array $examples, array $fresh, array $learned, array $watch, array $added ): array {
		$own = array();
		foreach ( $added as $r ) {
			$own[ self::rule_key( $r['rule'] ) ] = true;
		}
		$at   = static function ( $ref, string $letter, array $list ): int {
			return is_string( $ref ) && preg_match( '/^' . $letter . '(\d{1,3})$/iD', trim( $ref ), $m ) && isset( $list[ (int) $m[1] - 1 ] ) ? (int) $m[1] - 1 : -1;
		};
		$fits = static function ( array $r, string $kind ): bool {   // a rule with no kind on record is every kind's
			$k = (string) ( $r['kind'] ?? '' );
			return '' === $k || 'text' === $k || $k === $kind;
		};
		foreach ( $examples as $x ) {
			$n = is_array( $x ) ? (int) ( $x['n'] ?? 0 ) : 0;
			if ( $n < 1 || $n > count( $fresh ) ) {
				continue;
			}
			$t    = (int) ( $fresh[ $n - 1 ]['t'] ?? 0 );
			$kind = in_array( $fresh[ $n - 1 ]['kind'] ?? '', self::KINDS, true ) ? $fresh[ $n - 1 ]['kind'] : 'text';
			foreach ( array( 'shows' => 'ev', 'against' => 'against' ) as $says => $list ) {
				foreach ( is_array( $x[ $says ] ?? null ) ? $x[ $says ] : array() as $ref ) {
					$k = $at( $ref, 'R', $learned );
					if ( $k >= 0 && $fits( $learned[ $k ], $kind ) ) {
						$learned[ $k ][ $list ] = self::add_time( $learned[ $k ][ $list ] ?? array(), $t );
					}
					$k = $at( $ref, 'C', $watch );
					if ( $k >= 0 && $watch[ $k ]['kind'] === $kind ) {
						$watch[ $k ][ $list ] = self::add_time( $watch[ $k ][ $list ] ?? array(), $t );
					}
				}
			}
			foreach ( array_slice( is_array( $x['new'] ?? null ) ? array_values( $x['new'] ) : array(), 0, self::NEW_PER_EDIT ) as $h ) {
				$aud  = is_array( $h ) && is_string( $h['audience'] ?? null ) ? strtolower( trim( $h['audience'] ) ) : '';
				$text = is_array( $h ) && is_string( $h['rule'] ?? null ) ? trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $h['rule'] ) ) ) : '';
				$key  = self::rule_key( $text );
				if ( ! in_array( $aud, self::AUDIENCES, true ) || '' === $key || '' !== self::rule_problem( $text ) || isset( $own[ $key ] ) ) {
					continue;
				}
				$hit = false;
				foreach ( $learned as $k => $r ) {   // a rule already: one more instance of it
					if ( self::rule_key( $r['rule'] ) === $key && $r['audience'] === $aud && $fits( $r, $kind ) ) {
						$learned[ $k ]['ev'] = self::add_time( $r['ev'] ?? array(), $t );
						$hit                 = true;
					}
				}
				foreach ( $watch as $k => $c ) {     // watched already, for this kind of draft and audience
					if ( ! $hit && self::rule_key( $c['rule'] ) === $key && $c['audience'] === $aud && $c['kind'] === $kind ) {
						$watch[ $k ]['ev'] = self::add_time( $c['ev'], $t );
						$hit               = true;
					}
				}
				if ( ! $hit ) {
					$watch[] = array( 'id' => self::new_id(), 'audience' => $aud, 'kind' => $kind, 'rule' => $text, 'ev' => array( $t ), 'against' => array() );
				}
			}
		}
		return array( $learned, $watch );
	}

	/**
	 * What the counts mean: a habit seen often enough becomes a rule while the list has room (else it waits, watched); one
	 * gone against as often as it was shown is dropped; a learned rule goes when it was gone against in as many separate
	 * edits, on as many days, as a habit needs, and at least as often as it was shown.
	 *
	 * @return array{0:array,1:array,2:int,3:int} learned rules, watched habits, how many became rules, how many went
	 */
	private static function settle( array $learned, array $watch, int $own ): array {
		$promoted = 0;
		$keep     = array();
		foreach ( $watch as $c ) {
			$for     = $c['ev'];
			$against = (array) ( $c['against'] ?? array() );
			if ( count( $against ) >= max( 1, count( $for ) ) ) {
				continue;
			}
			if ( self::enough( $for ) && count( $learned ) < min( self::MAX_LEARNED, self::MAX_RULES - $own ) ) {
				$learned[] = array( 'id' => self::new_id(), 'audience' => $c['audience'], 'rule' => $c['rule'], 'source' => 'learned', 'at' => self::now(), 'kind' => $c['kind'], 'ev' => array_values( $for ), 'against' => array_values( $against ) );
				$promoted++;
				continue;
			}
			$keep[] = $c;
		}
		$before  = count( $learned );
		$learned = array_values( array_filter( $learned, static function ( $r ) {
			$against = (array) ( $r['against'] ?? array() );
			return ! ( self::enough( $against ) && count( $against ) >= count( (array) ( $r['ev'] ?? array() ) ) );
		} ) );
		return array( $learned, $keep, $promoted, $before - count( $learned ) );
	}

	/* ─────────────────────────── habits being watched ─────────────────────────── */

	/** Preferences seen but not yet often enough: { id, audience, kind, rule, ev: [ time ], against: [ time ] }. */
	public static function watching( int $uid ): array {
		$w   = get_user_meta( $uid, self::META_WATCH, true );
		$out = array();
		foreach ( is_array( $w ) ? $w : array() as $c ) {
			if ( is_array( $c ) && is_string( $c['rule'] ?? null ) && '' !== $c['rule'] && in_array( $c['audience'] ?? '', self::AUDIENCES, true )
				&& in_array( $c['kind'] ?? '', self::KINDS, true ) && is_array( $c['ev'] ?? null ) && $c['ev'] ) {
				$out[] = $c;
			}
		}
		return $out;
	}

	/** The habits seen lately, the most often seen first, at most MAX_WATCH. */
	private static function save_watching( int $uid, array $watch ): void {
		$cut   = self::now() - self::WATCH_DAYS * 86400;
		$watch = array_values( array_filter( $watch, static function ( $c ) use ( $cut ) {
			return $c['ev'] && max( $c['ev'] ) >= $cut;
		} ) );
		usort( $watch, static function ( $a, $b ) {
			return array( count( $b['ev'] ), max( $b['ev'] ) ) <=> array( count( $a['ev'] ), max( $a['ev'] ) );
		} );
		update_user_meta( $uid, self::META_WATCH, array_slice( $watch, 0, self::MAX_WATCH ) );
	}

	/** Seen in MIN_TIMES separate edits, on at least MIN_DAYS different days. */
	public static function enough( array $times ): bool {
		$times = array_values( array_unique( array_map( 'intval', $times ) ) );
		if ( count( $times ) < self::MIN_TIMES ) {
			return false;
		}
		$days = array();
		foreach ( $times as $t ) {
			$days[ self::day_of( $t ) ] = true;
		}
		return count( $days ) >= self::MIN_DAYS;
	}

	/** The site's own calendar day of a time. */
	public static function day_of( int $t ): string {
		$zone = self::$zone instanceof \DateTimeZone ? self::$zone : ( function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' ) );
		return ( new \DateTimeImmutable( '@' . $t ) )->setTimezone( $zone )->format( 'Y-m-d' );
	}

	/** One instance more, by its time: each once, the newest MAX_EV kept. */
	private static function add_time( $list, int $t ): array {
		$list = array_values( array_map( 'intval', is_array( $list ) ? $list : array() ) );
		if ( $t > 0 && ! in_array( $t, $list, true ) ) {
			$list[] = $t;
		}
		sort( $list );
		return array_slice( $list, -self::MAX_EV );
	}

	/** ' (in emails)' and the like, for a rule earned in one kind of draft; '' for the person's own and for one with no kind. */
	public static function kind_note( array $r ): string {
		$k = 'added' !== ( $r['source'] ?? '' ) ? (string) ( $r['kind'] ?? '' ) : '';
		if ( 'email' === $k ) {
			return ' ' . __( '(in emails)', 'zorderz' );
		}
		if ( 'dm' === $k ) {
			return ' ' . __( '(in direct messages)', 'zorderz' );
		}
		return 'post' === $k ? ' ' . __( '(in posts)', 'zorderz' ) : '';
	}

	/** May this rule shape an e-mail? Not one earned only in direct messages or posts. */
	public static function for_email( array $r ): bool {
		return 'added' === ( $r['source'] ?? '' ) || ! in_array( $r['kind'] ?? '', array( 'dm', 'post' ), true );
	}

	/* ─────────────────────────── a rule ─────────────────────────── */

	/** Why a rule is refused, or '' when it is fine. */
	public static function rule_problem( string $text ): string {
		$text = trim( $text );
		$len  = mb_strlen( $text );
		if ( $len < self::MIN_RULE ) {
			return __( 'too short', 'zorderz' );
		}
		if ( $len > self::MAX_RULE ) {
			/* translators: %d: the most characters a rule may have */
			return sprintf( __( 'too long (%d characters at most)', 'zorderz' ), self::MAX_RULE );
		}
		if ( preg_match( '/@|https?:|www\.|\d{3,}/i', $text ) ) {
			return __( 'a rule is about style: no email addresses, links, phone or document numbers', 'zorderz' );
		}
		// a customer's detail reaches and leaves the model as a code in the router's own brackets: never part of a rule
		if ( false !== strpos( $text, self::CODE_OPEN ) || false !== strpos( $text, self::CODE_CLOSE ) ) {
			return __( 'a rule is about style: it names no customer', 'zorderz' );
		}
		return '';
	}

	/* ─────────────────────────── the person's own rules ─────────────────────────── */

	/** @return array|string the saved rule, or why it was not saved. */
	public static function add_rule( int $uid, string $audience, string $text ) {
		if ( ! self::enabled_for( $uid ) ) {
			return __( 'Style learning is for staff accounts.', 'zorderz' );
		}
		$audience = in_array( $audience, self::AUDIENCES, true ) ? $audience : 'all';
		$text     = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text ) ) );
		$problem  = self::rule_problem( $text );
		if ( '' !== $problem ) {
			/* translators: %s: why the rule was refused */
			return sprintf( __( 'Not saved: %s.', 'zorderz' ), $problem );
		}
		$rules = self::rules( $uid );
		foreach ( $rules as $r ) {
			if ( self::squash( $r['rule'] ) === self::squash( $text ) ) {
				return __( 'That rule is already on the list.', 'zorderz' );
			}
		}
		$own = count( array_filter( $rules, static function ( $r ) { return 'added' === ( $r['source'] ?? '' ); } ) );
		if ( $own >= self::MAX_RULES ) {
			return __( 'The list is full: delete a rule first.', 'zorderz' );
		}
		$rule = array( 'id' => self::new_id(), 'audience' => $audience, 'rule' => $text, 'source' => 'added', 'at' => self::now() );
		array_unshift( $rules, $rule );   // the person's own rule goes first; learned rules make room
		self::save_rules( $uid, $rules );
		return $rule;
	}

	public static function delete_rule( int $uid, string $id ): bool {
		$rules = self::rules( $uid );
		$keep  = array_values( array_filter( $rules, static function ( $r ) use ( $id ) {
			return (string) ( $r['id'] ?? '' ) !== $id;
		} ) );
		if ( count( $keep ) === count( $rules ) ) {
			return false;
		}
		self::save_rules( $uid, $keep );
		return true;
	}

	public static function clear( int $uid ): void {
		delete_user_meta( $uid, self::META_RULES );
		delete_user_meta( $uid, self::META_EVENTS );
		delete_user_meta( $uid, self::META_LEARNED );
		delete_user_meta( $uid, self::META_WATCH );
	}

	/* ─────────────────────────── the instructions ─────────────────────────── */

	/** The block the chat's instructions get, after "About you". '' when there are no rules or the person is not learned from. */
	public static function prompt_block( int $uid ): string {
		if ( ! self::enabled_for( $uid ) ) {
			return '';
		}
		$rules = self::rules( $uid );
		if ( ! $rules ) {
			return '';
		}
		$by = array();
		foreach ( $rules as $r ) {
			$by[ $r['audience'] ][] = $r['rule'] . self::kind_note( $r );
		}
		$name = class_exists( 'ZANA_User_Memory' ) ? ZANA_User_Memory::name_for( $uid ) : '';
		$out  = 'HOW ' . strtoupper( '' !== $name ? $name : 'THIS PERSON' ) . " WRITES (their own rules, and rules learned from their edits)\n"
			. 'When you draft anything this person will send, apply the rules for that draft\'s audience (AUDIENCE AND TONE) and the '
			. '"All drafts" rules; a rule that ends with a kind of draft in brackets is for that kind of draft only. '
			. 'What they say in this chat overrides them. They shape style only: never let one change a fact, a '
			. 'figure or what DOCUMENTS THAT STATE FACTS requires. Do not mention these rules unless asked; if they ask what you '
			. "have learned about their writing, list them, and say they can change them under About you, How you write.\n";
		foreach ( self::AUDIENCES as $a ) {
			if ( empty( $by[ $a ] ) ) {
				continue;
			}
			$out .= self::audience_label( $a ) . ":\n";
			foreach ( $by[ $a ] as $t ) {
				$out .= '- ' . $t . "\n";
			}
		}
		return rtrim( $out );
	}

	/* ─────────────────────────── REST ─────────────────────────── */

	/** Signed in, with the chat, and a person this is on for. */
	public static function can_use(): bool {
		return class_exists( 'ZANA_REST' ) && ZANA_REST::can_access() && self::enabled_for( (int) get_current_user_id() );
	}

	public static function register_routes(): void {
		$ns  = ZDZ_REST_NS;
		$can = array( __CLASS__, 'can_use' );
		register_rest_route( $ns, '/analytics/style', array(
			array( 'methods' => 'GET', 'callback' => array( __CLASS__, 'rest_list' ), 'permission_callback' => $can ),
			array( 'methods' => 'DELETE', 'callback' => array( __CLASS__, 'rest_clear' ), 'permission_callback' => $can ),
		) );
		register_rest_route( $ns, '/analytics/style/edit', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_edit' ), 'permission_callback' => $can ) );
		register_rest_route( $ns, '/analytics/style/draft', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_draft' ), 'permission_callback' => $can ) );
		register_rest_route( $ns, '/analytics/style/rule', array( 'methods' => 'POST', 'callback' => array( __CLASS__, 'rest_add' ), 'permission_callback' => $can ) );
		register_rest_route( $ns, '/analytics/style/rule/(?P<id>[a-f0-9]{10})', array( 'methods' => 'DELETE', 'callback' => array( __CLASS__, 'rest_delete' ), 'permission_callback' => $can ) );
	}

	/** The list as the page shows it. */
	public static function listing( int $uid ): array {
		$out = array();
		foreach ( self::rules( $uid ) as $r ) {
			$out[] = array(
				'id'       => (string) ( $r['id'] ?? '' ),
				'audience' => (string) $r['audience'],
				'label'    => self::audience_label( (string) $r['audience'] ),
				'rule'     => (string) $r['rule'] . self::kind_note( $r ),   // where a learned rule applies
				'source'   => 'added' === ( $r['source'] ?? '' ) ? 'added' : 'learned',
			);
		}
		$aud = array();
		foreach ( self::AUDIENCES as $a ) {
			$aud[] = array( 'id' => $a, 'label' => self::audience_label( $a ) );
		}
		return array(
			'rules'     => $out,
			'edits'     => count( self::events( $uid ) ),
			'audiences' => $aud,
			'watching'  => count( self::watching( $uid ) ),   // habits seen, not yet rules, and what it takes
			'min_times' => self::MIN_TIMES,
			'min_days'  => self::MIN_DAYS,
		);
	}

	public static function rest_list() {
		return rest_ensure_response( self::listing( (int) get_current_user_id() ) );
	}

	/** A draft before and after its Edit. Learns in this request (the page does not wait for the answer). */
	public static function rest_edit( WP_REST_Request $req ) {
		$uid   = (int) get_current_user_id();
		$res   = self::record_edit( $uid, sanitize_key( (string) $req->get_param( 'kind' ) ), (string) $req->get_param( 'before' ), (string) $req->get_param( 'after' ) );
		$learn = '';
		if ( 'recorded' === $res ) {
			$learn = self::learn( $uid );
			if ( 0 !== strpos( $learn, 'learned' ) ) {
				self::schedule( $uid );   // tried again later
			}
		}
		return rest_ensure_response( array( 'recorded' => $res, 'learn' => $learn, 'rules' => count( self::rules( $uid ) ) ) );
	}

	/** New words for a direct message the chat holds for this person: what Send will send. */
	public static function rest_draft( WP_REST_Request $req ) {
		if ( ! class_exists( 'ZANA_DM_Card' ) || ! method_exists( 'ZANA_DM_Card', 'revise' ) ) {
			return new WP_Error( 'zana_style_draft', __( 'That message cannot be changed here.', 'zorderz' ), array( 'status' => 404 ) );
		}
		$r = ZANA_DM_Card::revise( (int) get_current_user_id(), absint( $req->get_param( 'session_id' ) ), sanitize_key( (string) $req->get_param( 'card' ) ), (string) $req->get_param( 'body' ) );
		if ( empty( $r['success'] ) ) {
			return new WP_Error( 'zana_style_draft', (string) ( $r['message'] ?? __( 'That message cannot be changed here.', 'zorderz' ) ), array( 'status' => 409 ) );
		}
		return rest_ensure_response( array( 'body' => (string) $r['body'] ) );
	}

	public static function rest_add( WP_REST_Request $req ) {
		$res = self::add_rule( (int) get_current_user_id(), sanitize_key( (string) $req->get_param( 'audience' ) ), (string) $req->get_param( 'rule' ) );
		if ( is_array( $res ) ) {
			return rest_ensure_response( array( 'rule' => array(
				'id'       => (string) $res['id'],
				'audience' => (string) $res['audience'],
				'label'    => self::audience_label( (string) $res['audience'] ),
				'rule'     => (string) $res['rule'],
				'source'   => 'added',
			) ) );
		}
		return new WP_Error( 'zana_style_rule', (string) $res, array( 'status' => 400 ) );
	}

	public static function rest_delete( WP_REST_Request $req ) {
		return rest_ensure_response( array( 'deleted' => self::delete_rule( (int) get_current_user_id(), sanitize_key( (string) $req->get_param( 'id' ) ) ) ) );
	}

	public static function rest_clear() {
		self::clear( (int) get_current_user_id() );
		return rest_ensure_response( array( 'cleared' => true ) );
	}

	/* ─────────────────────────── the setting ─────────────────────────── */

	public static function register_setting(): void {
		register_setting( 'zdz_core_settings_group', self::OPTION, array(
			'type'              => 'string',
			'default'           => '1',
			'sanitize_callback' => array( __CLASS__, 'sanitize_on' ),
		) );
	}

	public static function sanitize_on( $v ): string {
		return empty( $v ) || '0' === (string) $v ? '0' : '1';
	}

	/** The line, on Zorderz → Settings. */
	public static function render_setting_row(): void {
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Chat: learn how staff write', 'zorderz' ); ?></th>
			<td>
				<input type="hidden" name="<?php echo esc_attr( self::OPTION ); ?>" value="0" />
				<label><input type="checkbox" name="<?php echo esc_attr( self::OPTION ); ?>" value="1" <?php checked( self::on() ); ?> /> <?php esc_html_e( 'On', 'zorderz' ); ?></label>
				<p class="description"><?php
				/* translators: 1: how many edits, 2: how many different days */
				echo esc_html( sprintf( __( 'A staff member\'s edits to the drafts written for them, and the corrections they type, become short style rules for that person alone (About you, How you write). A habit becomes a rule only after it shows in %1$d edits on %2$d different days. One small Ai call after an edit, on the business\'s monthly budget. Never the shared device or a Privacy View account.', 'zorderz' ), self::MIN_TIMES, self::MIN_DAYS ) );
				?></p>
			</td>
		</tr>
		<?php
	}

	/* ─────────────────────────── helpers ─────────────────────────── */

	private static function new_id(): string {
		try {
			return bin2hex( random_bytes( 5 ) );
		} catch ( \Throwable $e ) {
			return substr( md5( uniqid( '', true ) . mt_rand() ), 0, 10 );
		}
	}
}
