<?php
/**
 * ZANA_LLM_Client — the chat's one road to a model.
 *
 * Every model call this app makes goes through the platform's Ai router, ZDZ_Core_LLM::ask( $role, … ), as the caller
 * `sales-analytics` (a row of ZDZ_Core_LLM::CALLERS). There is no other road: no provider client, no model name, no
 * price in this app. Which model answers, what it costs and the monthly budget are the business's settings in the
 * router (Zorderz → Ai usage).
 *
 * WHAT THE ROUTER DOES FOR IT: codes customer details before anything leaves (ZDZ_Private; with no coder nothing is
 * sent), prices each call before sending, holds the month's budget, refuses the shared device, refuses anything outside
 * zero data retention, and says a failure as one.
 *
 * WHAT IT DOES ITSELF
 *   - the person's daily allowance (ZANA_Allowance): checked before a call, its cost added after;
 *   - a narrower line for one person's calls (filter `zana_llm_call_cap_usd`, e.g. the day's line for replies in a
 *     Messages thread): handed to the router as the call's cap, and nothing is sent once it is used up;
 *   - roles: a call that asks for the most effort is `reason`; a short form to fill in (quick_form(): which figures to
 *     read first, ZANA_Turn_Planner) is `classify`, inside the time in which that role uses the quick model; everything
 *     else `chat`;
 *   - the instructions in three parts: the part before SPLIT is the same for everyone and every call (sent as the
 *     router's system_prefix, cached for an hour, with CODES_NOTE at its end); the part before TIER_SPLIT is the same for
 *     everyone at one permission level (system_tier, its own cached block); the rest follows unmarked. The fixed parts
 *     are the business's own instructions (marked company text, so only the one-word name rules are off in them);
 *   - the web: a short, data-free question goes to the router's `web` role as it is; anything else gets a question-only
 *     web brief first, and the findings, or a "could not look it up" note, go in front of the call, which never carries
 *     the web;
 *   - pictures: the chat is not a registered picture sender, so a picture part is left out and the model is told;
 *   - the answer comes back coded; names_check() takes out a person's name the model wrote that it was never sent,
 *     then the codes are turned back into words for the person who asked (they were allowed to see what was coded);
 *   - an answer read as it is written: with $on_text set (ZANA_Live_Answer) and a router that can
 *     (ZDZ_Core_LLM::STREAM_ROLES), the finished lines so far go through the same names_check() and decoding and are
 *     handed over every second or so; the whole answer still arrives at the end, through the same steps as ever;
 *   - for the shared device (bounded(), ZANA_Shared_Device): the call says so to the router, which refuses every other one
 *     there, and a code in the answer becomes words only when the words were typed in this chat or are the business's own;
 *   - a call the router refuses as over its per-call cap is asked once more with its biggest data block cut to fit
 *     (ZANA_Data_Fit); data_cut says how much was left out, and the chat says so under the answer.
 *
 * chat() returns { ok, text, error, kind } and never throws.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_LLM_Client {

	/** This app's row in ZDZ_Core_LLM::CALLERS (its app id). */
	const CALLER = 'sales-analytics';

	/** Ends the fixed text that is the same for everyone (cached). */
	const SPLIT = "\n<<<ZANA-CACHE-SPLIT>>>\n";

	/** Ends the text that is the same for everyone at one permission level (cached on its own). */
	const TIER_SPLIT = "\n<<<ZANA-TIER-SPLIT>>>\n";

	const DEFAULT_S   = 150;
	const BRIEF_MAX_S = 45;
	const MAX_OUT     = 16384;
	const CAP_MILLI   = 1000;   // the router's default per-call cap ($1), counted when a call ends in an exception

	/**
	 * The router sends every customer as a code, and the model must be told so, or it writes made-up names beside real
	 * figures. At the end of the fixed text (cached), with the two brackets named by number: the router turns any that is
	 * written here into [ ], and the model would write what it sees.
	 */
	const CODES_NOTE = "CUSTOMER CODES (how customers reach you; this overrides any other instruction about writing names, before or after it).\n"
		. "To keep customers private, every customer's name, e-mail, phone and street in the data reaches you as a short code: the letter c, a colon and digits, or the letter e, a colon and letters and digits, between two special characters, Unicode U+27E6 before it and U+27E7 after it. The app turns each code back into the real words before anyone reads your answer.\n"
		. "- Wherever you name a customer, copy that customer's code from the data exactly, every character included, those two as well: never write them as ordinary square brackets, and never leave them out. The reader sees the real name.\n"
		. "- Never write a customer's name in words. Never guess, complete, shorten, translate or invent a name, and never describe a code (\"customer 123\").\n"
		. "- If you cannot find the code for a customer, write \"a customer\". A wrong name is far worse than no name.\n"
		. "- The same goes for an e-mail, phone or street: copy its code or leave it out.";

	const PICTURE_NOTE = '[A picture was attached here. The chat cannot read pictures yet: if the question needs it, say so plainly.]';

	/** Capitalised words that start labels and headings, never a person's name. */
	const NOT_NAMES = array( 'key', 'takeaway', 'takeaways', 'bottom', 'line', 'lines', 'year', 'years', 'over', 'month', 'months',
		'quarter', 'week', 'weeks', 'day', 'days', 'total', 'totals', 'grand', 'sub', 'subtotal', 'revenue', 'sales', 'growth', 'peaked',
		'peak', 'average', 'avg', 'top', 'biggest', 'largest', 'smallest', 'net', 'gross', 'change', 'trend', 'summary', 'note', 'notes',
		'what', 'why', 'how', 'where', 'who', 'which', 'when', 'this', 'that', 'these', 'those', 'the', 'and', 'for', 'from', 'with',
		'new', 'old', 'last', 'next', 'prior', 'previous', 'same', 'other', 'all', 'each', 'per', 'only', 'more', 'less', 'most', 'least',
		'up', 'down', 'still', 'open', 'paid', 'owed', 'due', 'overdue', 'invoice', 'invoices', 'estimate', 'estimates', 'job', 'jobs',
		'customer', 'customers', 'lead', 'leads', 'source', 'sources', 'product', 'products', 'service', 'services', 'region', 'area',
		'january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december',
		'jan', 'feb', 'mar', 'apr', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec', 'monday', 'tuesday', 'wednesday',
		'thursday', 'friday', 'saturday', 'sunday', 'spring', 'summer', 'fall', 'autumn', 'winter', 'season', 'chart', 'charts',
		'table', 'figure', 'step', 'option', 'plan', 'goal', 'risk', 'action', 'actions', 'next', 'steps', 'big', 'small', 'high', 'low' );

	const NAME_GONE = '[name not in our records]';

	/** @var int the person asking (0 for background work). */
	private $uid;
	/** @var string the last answer's finish: '', 'stop' or 'length'. */
	private $finish = '';
	/** @var array the last router answer's numbers (model, usd, tries), for the turn's record. */
	public $last_numbers = array();
	/** @var string|null what the answer call was sent, as words (null outside an answer call). */
	private $sent_plain = null;
	/** @var int characters of data this client's calls left out to fit one call's cost limit (ZANA_Data_Fit). */
	public $data_cut = 0;
	/** @var bool a call is being asked once more with its data cut: it is never cut again. */
	private $cutting = false;
	/** @var callable|null what sees an answer as it is written: fn( string $finished_lines ): ?bool, false to stop (ZANA_Live_Answer). */
	public $on_text = null;
	/** @var string|null the words an answer on the shared device may show although they were coded; null: not that device's call. */
	private $may_say = null;

	/** This client's calls are the shared device's own bounded ones: $may_say is what was typed there, and the business's own contact. */
	public function bounded( string $may_say ): self {
		$this->may_say = $may_say;
		return $this;
	}

	public function __construct( int $uid = 0 ) {
		$this->uid = $uid;
	}

	public function last_finish_reason(): string {
		return $this->finish;
	}

	/**
	 * The chat's one call.
	 *
	 * @param array $messages [ { role: system|user|assistant, content: string|parts } ]
	 * @param array $opts     budget_s (seconds the answer must arrive in), web (bool), reason (bool), max_tokens (int)
	 * @return array{ok:bool,text:string,error:string,kind:string}
	 */
	public function chat( array $messages, array $opts = array() ): array {
		$this->finish       = '';
		$this->last_numbers = array();
		if ( ! class_exists( 'ZDZ_Core_LLM' ) ) {
			return self::fail( __( 'The assistant isn\'t set up on this site yet (the site\'s Ai is missing).', 'zorderz' ), 'setup' );
		}
		if ( class_exists( 'ZANA_Agg_Lane' ) && ZANA_Agg_Lane::floor( $this->uid ) ) {
			return self::fail( ZANA_Agg_Lane::REFUSAL, 'refused' );   // totals only: no model for this account
		}
		$no = ZANA_Allowance::refusal( $this->uid );
		if ( null !== $no ) {
			return self::fail( $no, 'allowance' );
		}
		$budget   = isset( $opts['budget_s'] ) ? max( 15, (int) $opts['budget_s'] ) : self::DEFAULT_S;
		$deadline = time() + $budget;
		$role     = ! empty( $opts['reason'] ) ? 'reason' : 'chat';
		$max_out  = isset( $opts['max_tokens'] ) && (int) $opts['max_tokens'] > 0 ? (int) $opts['max_tokens'] : self::MAX_OUT;

		$web = ! empty( $opts['web'] );
		list( $system, $msgs ) = self::to_router( $messages );
		$flat = '' !== trim( $system ) ? array_merge( array( array( 'role' => 'system', 'content' => self::without_marks( $system ) ) ), $msgs ) : $msgs;
		if ( $web && ZDZ_Core_LLM::web_safe( $flat ) ) {
			// a short question on its own: the web role takes it as it is
			return $this->ask( 'web', $system, $msgs, $max_out, $deadline );
		}
		if ( $web ) {
			$note       = $this->web_brief( $messages, min( self::BRIEF_MAX_S, (int) floor( $budget / 3 ) ) );
			// after the fixed text, so it joins the part after the split mark: the findings change every question and
			// must never ride in the cached, company-marked fixed text
			$messages[] = array( 'role' => 'system', 'content' => $note );
			list( $system, $msgs ) = self::to_router( $messages );
		}
		// a name the model writes that is nowhere in what it was sent is taken out (names_check works on the answer while
		// it is still coded: a real customer is a code there, so a name from the records is never touched)
		$this->sent_plain = $system . "\n" . self::plain_of( $msgs );
		try {
			return $this->ask( $role, $system, $msgs, $max_out, $deadline );
		} finally {
			$this->sent_plain = null;
		}
	}

	/**
	 * A picture or a PDF as words: the one call of the chat that sends a file as it is. The router takes it only while the
	 * administrator's setting is on (ZDZ_Core_LLM::may_send_documents()).
	 *
	 * @param array $part { type: image, media_type, data } or { type: pdf, data }: base64
	 * @return array{ok:bool,text:string,error:string,kind:string}
	 */
	public function read_file( string $rule, array $part, int $deadline ): array {
		$this->last_numbers = array();
		if ( ! class_exists( 'ZDZ_Core_LLM' ) ) {
			return self::fail( __( 'The assistant isn\'t set up on this site yet (the site\'s Ai is missing).', 'zorderz' ), 'setup' );
		}
		$no = ZANA_Allowance::refusal( $this->uid );
		if ( null !== $no ) {
			return self::fail( $no, 'allowance' );
		}
		return $this->ask( 'read_document', $rule, array( array( 'role' => 'user', 'content' => array( array( 'type' => 'text', 'text' => 'Write down what is in this file.' ), $part ) ) ), self::MAX_OUT, $deadline );
	}

	/** The longest and the shortest a short form may take, in seconds: under the shortest there is no quick lane. */
	const FORM_MAX_S = 30;
	const FORM_MIN_S = 15;

	/**
	 * The time, in seconds, inside which the router answers a short form with the quick model; 0 when it would not: no
	 * quick model of its own on this site, the role given to another model, or the chat held to the primary one.
	 */
	public static function form_seconds(): int {
		if ( ! class_exists( 'ZDZ_Core_LLM' ) || self::primary_only() ) {
			return 0;
		}
		$row = ZDZ_Core_LLM::role( 'classify' );
		$m   = ZDZ_Core_LLM::models();
		if ( ! is_array( $row ) || '' === (string) ( $m['quick'] ?? '' ) || $m['quick'] === $m['primary'] ) {
			return 0;
		}
		if ( $row['model'] === $m['quick'] ) {
			return self::FORM_MAX_S;
		}
		$s = $row['model'] === $m['primary'] ? min( self::FORM_MAX_S, (int) $row['quick_line_s'] - 2 ) : 0;   // the router's own line, less a moment to get there
		return $s >= self::FORM_MIN_S ? $s : 0;
	}

	/**
	 * A short form, filled in by the quick model: its words, '' when the call gave none, null when it was not asked (no
	 * quick lane here, no allowance left). Never asked a second time by this client; never read as it is written.
	 */
	public function quick_form( string $system, array $msgs, int $max_out = 1500 ): ?string {
		$this->last_numbers = array();
		$s                  = self::form_seconds();
		if ( $s <= 0 || null !== ZANA_Allowance::refusal( $this->uid ) || ( class_exists( 'ZANA_Agg_Lane' ) && ZANA_Agg_Lane::floor( $this->uid ) ) ) {
			return null;
		}
		foreach ( $msgs as $i => $m ) {
			$msgs[ $i ]['content'] = self::documents_as_numbers( 'assistant', self::text_of( $m['content'] ?? '' ) );   // an answer may stand in any of them
		}
		$r = $this->ask( 'classify', $system, $msgs, $max_out, time() + $s );
		return empty( $r['ok'] ) ? '' : (string) $r['text'];
	}

	/* ---------------------------------------------------------------- the router */

	private function ask( string $role, string $system, array $msgs, int $max_out, int $deadline ): array {
		$cap = self::call_cap( $this->uid );
		if ( null !== $cap && $cap <= 0 ) {
			return self::fail( __( 'Today\'s Ai limit for this has been reached, so nothing was sent.', 'zorderz' ), 'allowance' );
		}
		try {
			$r = ZDZ_Core_LLM::ask( $role, $this->request( $role, $system, $msgs, $max_out ), array(
				'caller'       => self::CALLER,
				'user_id'      => $this->uid,
				'deadline'     => $deadline,
				'primary_only' => self::primary_only(),
			) + ( null !== $cap ? array( 'cap_usd' => $cap ) : array() ) + ( null !== $this->may_say ? array( 'shared_device' => true ) + ZANA_Shared_Device::call_options() : array() ) + $this->as_written( $role ) );
		} catch ( \Throwable $e ) {
			// the router books a call that threw at its whole hold; the day counts the per-call cap the same way
			ZANA_Allowance::add_milli( $this->uid, self::CAP_MILLI );
			error_log( 'ZANA_LLM_Client: the Ai router threw (' . get_class( $e ) . ').' );
			return self::fail( __( 'The Ai couldn\'t answer that just now. Try again in a minute.', 'zorderz' ), 'transport' );
		}
		// ── Over the per-call cap (BEGIN): the call's biggest data block is cut from its end to fit, and the call is asked
		// once more (ZANA_Data_Fit). The refused call cost nothing; a refusal a cut cannot fix is said in words below. ──
		if ( ! $this->cutting && 'web' !== $role && is_wp_error( $r ) && 'zdz_llm_money' === $r->get_error_code() && class_exists( 'ZANA_Data_Fit' ) ) {
			$line = method_exists( __CLASS__, 'call_cap' ) ? self::call_cap( $this->uid ) : null;   // a narrower line for this person, when one applies
			$cut  = ZANA_Data_Fit::cut( $system, $msgs, ZANA_Data_Fit::fit_bytes( $role, $max_out, is_numeric( $line ) ? (float) $line : null ) );
			if ( null !== $cut ) {
				ZANA_Allowance::add_milli( $this->uid, (int) ( ( (array) $r->get_error_data() )['usd_milli'] ?? 0 ) );
				$this->data_cut += (int) $cut[2];
				if ( null !== $this->sent_plain ) {
					$this->sent_plain = $cut[0] . "\n" . self::plain_of( $cut[1] );
				}
				error_log( 'ZANA_LLM_Client: a call over its cost limit was asked once more with ' . (int) $cut[2] . ' characters of data cut from its end.' );
				$this->cutting = true;
				try {
					return $this->ask( $role, $cut[0], $cut[1], $max_out, $deadline );
				} finally {
					$this->cutting = false;
				}
			}
		}
		// ── Over the per-call cap (END) ──
		return $this->answered( $r );
	}

	/* ---------------------------------------------------------------- an answer as it is written */

	/** Seconds between two looks at an answer that is being written (tests set 0). */
	public static $look_every_s = 1.2;

	/** Tests hand in the roles; else the router's own list (none: every answer arrives whole). */
	public static $stream_roles = null;

	/** Can the router hand over an answer of this role as it is written? */
	public static function reads_along( string $role ): bool {
		$roles = null !== self::$stream_roles ? self::$stream_roles : ( defined( 'ZDZ_Core_LLM::STREAM_ROLES' ) ? constant( 'ZDZ_Core_LLM::STREAM_ROLES' ) : array() );
		return in_array( $role, (array) $roles, true );
	}

	/**
	 * The router option that hands an answer call over as it is written, or nothing (no one is reading, another kind of
	 * call, a router that cannot). Finished lines only: the names check decides on a whole line, where a figure may come
	 * after a name, so the line being written waits until it ends.
	 */
	private function as_written( string $role ): array {
		if ( ! is_callable( $this->on_text ) || null === $this->sent_plain || null !== $this->may_say || ! self::reads_along( $role ) ) {
			return array();
		}
		$last = 0.0;
		$team = null;
		return array( 'on_text' => function ( $coded ) use ( &$last, &$team ) {
			$text = (string) $coded;
			$end  = strrpos( $text, "\n" );
			$now  = microtime( true );
			if ( false === $end || $now - $last < (float) self::$look_every_s ) {
				return null;
			}
			$last = $now;
			$team = null === $team ? self::team_names() : $team;
			$text = self::names_check( substr( $text, 0, $end + 1 ), (string) $this->sent_plain, $team );   // still coded, as answered() does
			return call_user_func( $this->on_text, self::decode( $text ) );
		} );
	}

	/** The router request: the fixed part first (cached), the level's part next (cached on its own), then the rest. */
	public function request( string $role, string $system, array $msgs, int $max_out ): array {
		$req = array(
			'system'     => $system,
			'messages'   => $msgs,
			'max_output' => $max_out,
		);
		if ( 'web' === $role ) {
			$req['system'] = trim( self::without_marks( $system ) );
			return $req;
		}
		list( $prefix, $rest ) = self::split_system( $system );
		list( $tier, $rest )   = self::split_tier( $rest );
		if ( '' !== $prefix ) {
			$req['system_prefix']         = $prefix . "\n\n" . self::CODES_NOTE;
			$req['system_prefix_company'] = true;   // the business's own instructions: no one-word name rules in them
			if ( '' !== $tier ) {
				$req['system_tier']         = $tier;
				$req['system_tier_company'] = true;
			}
			$req['system'] = $rest;
		} else {
			$req['system'] = self::without_marks( ( '' !== $tier ? $tier . "\n\n" : '' ) . $rest ) . "\n\n" . self::CODES_NOTE;
		}
		$req['cache_latest'] = false;
		return $req;
	}

	/**
	 * The shared device, read the way the Ai router reads it (ZDZ_Core_LLM::is_kiosk: its capability, its role, or the
	 * hierarchy's word for it), so the chat and the router never disagree about who it is.
	 */
	public static function is_shared_device( int $uid ): bool {
		if ( $uid <= 0 ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Core_LLM' ) ) {
			return (bool) ZDZ_Core_LLM::is_kiosk( $uid );
		}
		if ( class_exists( 'ZDZ_Hierarchy' ) && method_exists( 'ZDZ_Hierarchy', 'is_kiosk' ) && ZDZ_Hierarchy::is_kiosk( $uid ) ) {
			return true;
		}
		return class_exists( 'ZDZ_User_Roles' ) && method_exists( 'ZDZ_User_Roles', 'is_shared_device' ) && ZDZ_User_Roles::is_shared_device( $uid );
	}

	/**
	 * A line narrower than the router's own per-call cap for this person's next call, in dollars (filter
	 * `zana_llm_call_cap_usd`: null when there is none). The router books no more than it for the call (its hold), so a
	 * daily line is never crossed by a call; 0 or less means the line is used up and nothing is sent. A value that is
	 * not a number counts as used up: a line that cannot be read is never ignored.
	 */
	public static function call_cap( int $uid ): ?float {
		if ( ! function_exists( 'apply_filters' ) ) {
			return null;
		}
		$cap = apply_filters( 'zana_llm_call_cap_usd', null, $uid );
		if ( null === $cap ) {
			return null;
		}
		return is_numeric( $cap ) ? (float) $cap : 0.0;
	}

	/** May a business pin the chat to its primary model (the router's rule 14)? Off unless it says so. */
	public static function primary_only(): bool {
		return function_exists( 'apply_filters' ) && (bool) apply_filters( 'zana_llm_primary_only', false );
	}

	private function answered( $r ): array {
		if ( is_wp_error( $r ) ) {
			$d = (array) $r->get_error_data();
			ZANA_Allowance::add_milli( $this->uid, (int) ( $d['usd_milli'] ?? 0 ) );
			return self::error_words( $r );
		}
		$r = is_array( $r ) ? $r : array();
		ZANA_Allowance::add_milli( $this->uid, (int) ceil( (float) ( $r['usd'] ?? 0 ) * 1000 ) );
		$this->last_numbers = array( 'model' => (string) ( $r['model'] ?? '' ), 'usd' => (float) ( $r['usd'] ?? 0 ), 'tries' => (int) ( $r['tries'] ?? 1 ) );
		$text = trim( (string) ( $r['text'] ?? '' ) );
		if ( '' === $text ) {
			return self::fail( __( 'The Ai gave back an empty answer.', 'zorderz' ), 'empty' );
		}
		$this->finish = 'max_tokens' === (string) ( $r['stop'] ?? '' ) ? 'length' : 'stop';
		if ( null !== $this->sent_plain ) {
			$text = self::names_check( $text, $this->sent_plain, self::team_names() );   // before decoding
		}
		return array( 'ok' => true, 'text' => null !== $this->may_say ? self::decode_only( $text, $this->may_say ) : self::decode( $text ), 'error' => '', 'kind' => '' );
	}

	/** A failure, in words the person can act on. */
	private static function fail( string $msg, string $kind ): array {
		return array( 'ok' => false, 'text' => '', 'error' => $msg, 'kind' => $kind );
	}

	/** The router's refusal or failure, in words a person can act on. */
	public static function error_words( $e ): array {
		$code = is_object( $e ) && method_exists( $e, 'get_error_code' ) ? (string) $e->get_error_code() : '';
		$msg  = is_object( $e ) && method_exists( $e, 'get_error_message' ) ? (string) $e->get_error_message() : '';
		switch ( $code ) {
			case 'zdz_llm_unreachable':
			case 'zdz_llm_time':
				return self::fail( __( 'The Ai is busy or didn\'t answer in time. Try again in a minute.', 'zorderz' ), 'transport' );
			case 'zdz_llm_no_key':
				return self::fail( __( 'The assistant\'s Ai key isn\'t set up. An admin checks Zorderz → Credentials.', 'zorderz' ), 'setup' );
			case 'zdz_llm_kiosk':
				return self::fail( __( 'The assistant is not available on the shared device.', 'zorderz' ), 'kiosk' );
			case 'zdz_llm_empty':
				return self::fail( __( 'The Ai gave back an empty answer.', 'zorderz' ), 'empty' );
			case 'zdz_llm_cancelled':
				return self::fail( __( 'This answer was stopped before it was finished.', 'zorderz' ), 'cancelled' );
			case 'zdz_llm_budget':
			case 'zdz_llm_month':
				return self::fail( '' !== $msg ? $msg : __( 'The site\'s monthly Ai budget does not allow this call. An admin checks Zorderz → Ai usage.', 'zorderz' ), 'budget' );
			case 'zdz_llm_money':   // over one call's cost limit, and cutting its data could not make it fit
				return self::fail( __( 'That question needs more than one Ai answer may cost right now. Ask about a shorter period or a narrower question.', 'zorderz' ), 'money' );
		}
		// The router's own words are written for a person already; a code alone is not.
		return self::fail( '' !== $msg ? $msg : __( 'The Ai couldn\'t answer that just now.', 'zorderz' ), 'other' );
	}

	/** Tests hand in the coder's decode: callable( $text ) => string. */
	public static $decoder = null;

	/** The router's codes back to the words, for the person who asked. */
	public static function decode( string $text ): string {
		if ( is_callable( self::$decoder ) ) {
			return (string) call_user_func( self::$decoder, $text );
		}
		if ( class_exists( 'ZDZ_Private' ) && method_exists( 'ZDZ_Private', 'for' ) ) {
			$c = ZDZ_Private::for( 'llm' );
			if ( $c && method_exists( $c, 'decode' ) ) {
				return (string) $c->decode( $text, true );
			}
		}
		return $text;
	}

	/** The router's codes back to the words only where $may_say holds them (a phone by its digits); every other one names nobody. */
	public static function decode_only( string $text, string $may_say ): string {
		$known  = mb_strtolower( (string) preg_replace( '/\s+/u', ' ', $may_say ) );
		$phones = preg_match_all( '/\+?\d[\d().\/ \-]{5,20}\d/', $may_say, $p ) ? array_map( static function ( $n ) { return (string) preg_replace( '/\D/', '', $n ); }, $p[0] ) : array();
		return (string) preg_replace_callback( '/\x{27E6}([ce]):[^\x{27E6}\x{27E7}]*\x{27E7}/u', static function ( $m ) use ( $known, $phones ) {
			$word = trim( self::decode( $m[0] ) );
			$same = mb_strtolower( (string) preg_replace( '/\s+/u', ' ', $word ) );
			if ( '' !== $same && false === mb_strpos( $word, "\u{27E6}" ) && ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $same, '/' ) . '(?![\p{L}\p{N}])/u', $known )
				|| ( ! preg_match( '/\p{L}/u', $word ) && in_array( (string) preg_replace( '/\D/', '', $word ), $phones, true ) ) ) ) {
				return $word;
			}
			return 'c' === $m[1] ? __( 'a customer', 'zorderz' ) : __( '(not shown here)', 'zorderz' );
		}, $text );
	}

	/* ---------------------------------------------------------------- the names check */

	/** The words of the router messages, as sent before coding. */
	public static function plain_of( array $msgs ): string {
		$out = array();
		foreach ( $msgs as $m ) {
			$c = $m['content'] ?? '';
			if ( is_string( $c ) ) {
				$out[] = $c;
			} elseif ( is_array( $c ) ) {
				foreach ( $c as $p ) {
					if ( is_array( $p ) && isset( $p['text'] ) && is_string( $p['text'] ) ) {
						$out[] = $p['text'];
					}
				}
			}
		}
		return implode( "\n", $out );
	}

	/** More of the small words of German than of English. */
	private static function is_german( string $text ): bool {
		$t = mb_strtolower( $text );
		return preg_match_all( '/(?<!\p{L})(?:der|die|das|dem|des|und|ist|sind|war|nicht|mit|f\x{00FC}r|von|vom|auf|ein|eine|einen|einem|im|am|zum|zur|bei|pro|noch|diese[mnrs]?|ihre?[mnr]?|betr\x{00E4}gt|kunden?|rechnung(?:en)?)(?!\p{L})/u', $t )
			> preg_match_all( '/(?<!\p{L})(?:the|and|is|are|was|were|of|to|for|with|from|this|that|your|you|on|in|at|by|pro|die)(?!\p{L})/u', $t );
	}

	/** The people who work here (their names are never "made up"). */
	public static function team_names(): array {
		$out = array();
		if ( function_exists( 'get_users' ) ) {
			foreach ( (array) get_users( array( 'fields' => array( 'display_name' ), 'number' => 300 ) ) as $u ) {
				$out[] = (string) ( is_object( $u ) ? ( $u->display_name ?? '' ) : $u );
			}
		}
		return $out;
	}

	/**
	 * Every customer in the data reaches the model as a code, so in the answer as it comes back (still coded) a person's
	 * name written in words that appears nowhere in what the model was sent did not come from the records. On a line
	 * that carries a figure (an amount of money, or a table row with a digit) -- where a made-up name passes for a real
	 * customer -- a run of two or three capitalised words is replaced with NAME_GONE when its last word was never sent.
	 * A run that holds a label word ("Key Takeaway", "August Revenue") or is made of one team member's name stays. The
	 * answer ends by saying how many were taken out. JSON is left alone, and so is German, which writes every noun with a
	 * capital: "Ihr Umsatz" and "Offene Rechnungen" are nobody's names.
	 */
	public static function names_check( string $answer, string $sent, array $team = array() ): string {
		$t = trim( $answer );
		if ( '' === $t || ( ( '{' === $t[0] || '[' === $t[0] ) && null !== json_decode( $t, true ) ) || self::is_german( $t ) ) {
			return $answer;
		}
		$seen = array();
		if ( preg_match_all( '/[\p{L}][\p{L}\'’\-]*/u', $sent, $m ) ) {
			foreach ( $m[0] as $w ) {
				$seen[ mb_strtolower( (string) preg_replace( '/[\'’]s$/u', '', $w ) ) ] = true;
			}
		}
		$team_w = array();
		foreach ( $team as $n ) {
			$ws = preg_split( '/\s+/u', mb_strtolower( trim( (string) $n ) ), -1, PREG_SPLIT_NO_EMPTY );
			if ( $ws ) {
				$team_w[] = $ws;
			}
		}
		$not   = array_flip( self::NOT_NAMES );
		$gone  = array();
		$own   = class_exists( 'ZDZ_Business_Profile' ) ? trim( ZDZ_Business_Profile::sign() ) : '';
		$own   = '' !== $own ? preg_quote( $own, '/' ) . '|' : '';
		$money = '/(?:' . $own . '\p{Sc})\s?\d|\d[\d.,]*\s*(?:' . $own . '\p{Sc}|(?:dollars|euros|pounds)\b)/iu';
		$lines = preg_split( '/(\r\n|\n)/', $answer, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $lines as $i => $line ) {
			if ( 1 === $i % 2 ) {
				continue;
			}
			$figure = preg_match( $money, $line ) || ( preg_match( '/^\s*\|/', $line ) && preg_match( '/\d/', $line ) );
			if ( ! $figure ) {
				continue;
			}
			$word = '\p{Lu}(?=[\p{L}\'’\-]*\p{Ll})[\p{L}\'’\-]+';
			$out  = preg_replace_callback(
				'/(?<![\p{L}\'’\-])' . $word . '(?:[ \t]+(?:\p{Lu}\.|' . $word . ')){1,2}(?![\p{L}])/u',
				function ( $mm ) use ( $seen, $team_w, $not, &$gone ) {
					$whole = $mm[0];
					$words = array();
					foreach ( preg_split( '/[ \t]+/', $whole ) as $w ) {
						$words[] = mb_strtolower( (string) preg_replace( '/[\'’]s$/u', '', rtrim( $w, '.' ) ) );
					}
					foreach ( $words as $w ) {
						if ( isset( $not[ $w ] ) ) {
							return $whole;   // a label word: "Key Takeaway", "August Revenue"
						}
					}
					foreach ( $team_w as $tw ) {
						if ( ! array_diff( array_filter( $words, function ( $w ) { return mb_strlen( $w ) > 2; } ), $tw ) ) {
							return $whole;   // every word is in one team member's name
						}
					}
					$last = end( $words );
					if ( mb_strlen( $last ) < 3 || isset( $seen[ $last ] ) ) {
						return $whole;
					}
					$gone[ $whole ] = true;
					return self::NAME_GONE;
				},
				$line
			);
			$lines[ $i ] = is_string( $out ) ? $out : $line;
		}
		if ( ! $gone ) {
			return $answer;
		}
		$n = count( $gone );
		return implode( '', $lines ) . "\n\n---\n_" . sprintf(
			/* translators: %d: how many names were taken out */
			_n( 'Names check: %d name the Ai wrote is not in the records, so it was taken out. The figures beside it come from the records.', 'Names check: %d names the Ai wrote are not in the records, so they were taken out. The figures beside them come from the records.', $n, 'zorderz' ),
			$n
		) . '_';
	}

	/* ---------------------------------------------------------------- shapes */

	/** The split marks, taken out of a text that is not split (a web question, an unsplit prompt). */
	public static function without_marks( string $text ): string {
		return str_replace( array( trim( self::SPLIT ), trim( self::TIER_SPLIT ) ), '', $text );
	}

	/**
	 * A joined system text cut into ( the fixed part, the rest ) at the split mark; ( '', all ) when there is none. Any
	 * other split mark is taken out of the rest (only the first one cuts).
	 */
	public static function split_system( string $system ): array {
		$mark = trim( self::SPLIT );
		$at   = strpos( $system, $mark );
		if ( false === $at ) {
			return array( '', $system );
		}
		return array( rtrim( substr( $system, 0, $at ) ), ltrim( str_replace( $mark, '', substr( $system, $at + strlen( $mark ) ) ) ) );
	}

	/** ( the part before the tier mark, the rest ), or ( '', all ) when there is no mark. */
	public static function split_tier( string $rest ): array {
		$mark = trim( self::TIER_SPLIT );
		$at   = strpos( $rest, $mark );
		if ( false === $at ) {
			return array( '', $rest );
		}
		return array( trim( substr( $rest, 0, $at ) ), ltrim( str_replace( $mark, '', substr( $rest, $at + strlen( $mark ) ) ) ) );
	}

	/**
	 * Chat messages to the router's: every system message joined into one system text, user and assistant turns in
	 * order, same-role neighbours joined, the first turn a user's, picture parts left out (with a note).
	 *
	 * @return array { 0: system string, 1: router messages }
	 */
	public static function to_router( array $messages ): array {
		$system = array();
		$turns  = array();
		foreach ( $messages as $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			$role = (string) ( $m['role'] ?? 'user' );
			$text = self::documents_as_numbers( $role, self::text_of( $m['content'] ?? '' ) );
			if ( 'system' === $role ) {
				if ( '' !== trim( $text ) ) {
					$system[] = $text;
				}
				continue;
			}
			$role = in_array( $role, array( 'assistant', 'bot' ), true ) ? 'assistant' : 'user';
			if ( '' === trim( $text ) ) {
				continue;
			}
			$n = count( $turns );
			if ( $n && $turns[ $n - 1 ]['role'] === $role ) {
				$turns[ $n - 1 ]['content'] .= "\n\n" . $text;
			} else {
				$turns[] = array( 'role' => $role, 'content' => $text );
			}
		}
		if ( $turns && 'assistant' === $turns[0]['role'] ) {
			array_unshift( $turns, array( 'role' => 'user', 'content' => '(The conversation so far.)' ) );
		}
		return array( implode( "\n\n", $system ), $turns );
	}

	/** Documents of the library go to the model by their numbers, in an answer of the chat with their titles too (ZANA_Vault_Links::numbers_only()). */
	private static function documents_as_numbers( string $role, string $text ): string {
		return class_exists( 'ZANA_Vault_Links' ) ? ZANA_Vault_Links::numbers_only( $text, in_array( $role, array( 'assistant', 'bot' ), true ) ) : $text;
	}

	/** A message's text: a string, or content parts (text kept, a picture replaced by a note). */
	public static function text_of( $content ): string {
		if ( is_string( $content ) ) {
			return $content;
		}
		$out = array();
		foreach ( (array) $content as $p ) {
			if ( ! is_array( $p ) ) {
				continue;
			}
			$t = (string) ( $p['type'] ?? '' );
			if ( 'text' === $t && isset( $p['text'] ) ) {
				$out[] = (string) $p['text'];
			} elseif ( in_array( $t, array( 'image_url', 'image', 'file', 'input_image', 'pdf' ), true ) ) {
				$out[] = self::PICTURE_NOTE;
			}
		}
		return implode( "\n", $out );
	}

	/* ---------------------------------------------------------------- the web brief */

	/** The question alone: everything from the first data block on is cut, and the "USER QUESTION:" label. */
	public static function brief_question( string $text ): string {
		$cuts = array( 'DATA AVAILABLE', '=== INVOICES' );
		foreach ( ZANA_Markers::fence_tokens() as $t ) {
			$cuts[] = $t;
		}
		foreach ( $cuts as $cut ) {
			$p = strpos( $text, $cut );
			if ( false !== $p ) {
				$text = substr( $text, 0, $p );
			}
		}
		$text = (string) preg_replace( '/^\s*USER QUESTION:\s*/i', '', $text );
		return trim( mb_substr( $text, 0, 1500 ) );
	}

	/** What the model is told when there are no web findings. */
	public static function no_web_note(): string {
		return 'Note: live web search is not available for this answer. If the question needs current information from the web, say plainly that you could not look it up, and do not invent it.';
	}

	/** Findings for the question alone, from the router's web role; the no-web note when there are none. */
	private function web_brief( array $messages, int $secs ): string {
		$q = '';
		for ( $i = count( $messages ) - 1; $i >= 0; $i-- ) {
			if ( 'user' === ( $messages[ $i ]['role'] ?? '' ) ) {
				$q = self::text_of( $messages[ $i ]['content'] ?? '' );
				break;
			}
		}
		$q   = self::brief_question( class_exists( 'ZANA_Attach' ) ? ZANA_Attach::without_names( $q ) : $q );   // no file, and no name of one
		$cap = self::call_cap( $this->uid );
		if ( '' === $q || $secs < 15 || null !== ZANA_Allowance::refusal( $this->uid ) || ( null !== $cap && $cap <= 0 ) ) {
			return self::no_web_note();
		}
		try {
			$r = ZDZ_Core_LLM::ask( 'web', array(
				'system'   => 'You are the web-research step for another model. Search the web for what the question needs and return concise factual findings with concrete figures and dates, each followed by the exact URL it came from. Say when sources disagree or the web is inconclusive. Never invent a figure or a URL.',
				'messages' => array( array( 'role' => 'user', 'content' => $q ) ),
			), array(
				'caller'   => self::CALLER,
				'user_id'  => $this->uid,
				'deadline' => time() + $secs,
			) + ( null !== $cap ? array( 'cap_usd' => $cap ) : array() ) );
		} catch ( \Throwable $e ) {
			ZANA_Allowance::add_milli( $this->uid, self::CAP_MILLI );
			error_log( 'ZANA_LLM_Client: the web brief threw (' . get_class( $e ) . ').' );
			return self::no_web_note();
		}
		if ( is_wp_error( $r ) ) {
			ZANA_Allowance::add_milli( $this->uid, (int) ( ( (array) $r->get_error_data() )['usd_milli'] ?? 0 ) );
			return self::no_web_note();
		}
		ZANA_Allowance::add_milli( $this->uid, (int) ceil( (float) ( $r['usd'] ?? 0 ) * 1000 ) );
		$brief = trim( self::decode( (string) ( $r['text'] ?? '' ) ) );
		return '' === $brief
			? self::no_web_note()
			: "WEB FINDINGS (from a separate web search; first-pass, unverified -- cite them as such):\n" . $brief;
	}
}
