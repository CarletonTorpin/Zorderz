<?php
/**
 * Shared Poe API Client — the one client of the Poe model gateway.
 *
 * The gateway owns the endpoint and reads the API key from Core settings; the model
 * handle is resolved through ZDZ_Model_Registry. A request is built once, the same
 * way for every caller:
 *   - `stream:false` (Poe otherwise answers SSE and json_decode() returns null);
 *   - one reasoning knob, the one the model's family takes (thinking_level,
 *     thinking_budget or output_effort), from the `zdz_reasoning_families` map: a
 *     knob of another family is TRANSLATED to it, never dropped, and when the
 *     caller asks for nothing, nothing is sent (a wrong knob is a 400, or switches
 *     thinking off without a word);
 *   - the handle run through ZDZ_Model_Registry::remap() before the body is
 *     built, so a withdrawn model's handle becomes its successor's;
 *   - on a failure another model might not have (ZDZ_Model_Registry::fails_over():
 *     400 / 404 / 408 / 413 / 422, 429, 5xx, 529, and a time-out when the call has a
 *     budget and time is left; never 401 / 403, a key problem), ONE immediate retry (no
 *     worker-holding sleep) with the registry's fallback handle; with no fallback
 *     configured the error is returned. A handle that answered 404 is remembered
 *     for an hour and not asked again as a fallback;
 *   - a last look at every text (nobody_in()): the gateway passes questions on, so a name the site knows, a phone, a
 *     street, an e-mail, or an access code that a caller left in is taken out here and counted in the log, never
 *     quoted there; where the names cannot be looked for, nothing is sent;
 *   - web search only for a model that can search (ZDZ_Model_Registry::web_capable()).
 *     A call for one that cannot first asks the registry's `web` slot for findings
 *     (only a short, text-only question travels to the web: ZDZ_Core_LLM::web_safe())
 *     and hands them over as context, with web search off; with no findings, the model
 *     is told it could not look anything up, so it says so instead of guessing.
 *
 * Two return surfaces:
 *   - query():   string — the assistant text, or '' on any failure; failures are
 *     logged.
 *   - request(): array|WP_Error — a WP_Error carries the HTTP status in its error
 *     data (['status','model','body']). query() wraps request().
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zdz-plain-words.php';   // nobody_in(): no question without a last look at it

class ZDZ_Core_Poe {

	private string $api_key;
	private string $default_model;
	private string $endpoint = 'https://api.poe.com/v1/chat/completions';

	public function __construct( string $api_key = '', string $model = '' ) {
		$this->api_key = $api_key;
		if ( '' === $this->api_key && class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_poe_api_key' ) ) {
			$this->api_key = (string) ZDZ_Core_Settings::get_poe_api_key();
		}
		// No model given: the registry resolves the platform's base model.
		$this->default_model = $model;
		if ( '' === $this->default_model && class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_ai_model' ) ) {
			$this->default_model = (string) ZDZ_Core_Settings::get_ai_model();
		}
	}

	/**
	 * The rich request surface. Resolve → remap → build → post (→ retry once), and
	 * return either a success array or a WP_Error whose error_data carries the HTTP
	 * status so a caller can diagnose the failure.
	 *
	 * Two caller-side knobs are read here and never sent: `_budget_s` (int, seconds) caps
	 * the HTTP wait so a caller with a deadline is never held past it (never under 15 s),
	 * and `_no_failover` (bool) answers from exactly the model asked for or not at all,
	 * skipping the fallback retry (the Ai router sends a role to Poe only by an admin's
	 * choice, and a fallback model is a choice nobody made).
	 *
	 * Every call is counted in the Ai ledger and against the monthly budget, when one is
	 * set (ZDZ_LLM_Meter). `_caller` (an app id) and `_role` (a kind of call) say whose row
	 * it is, `_coded` how many private details went as codes; `_counted` says that the
	 * caller counts it itself (the router). None of the four is sent. A call the budget does
	 * not allow is a WP_Error with the code zdz_budget or zdz_budget_unread.
	 *
	 * Customer details are coded, and unknown words held, by whoever asks: ZDZ_LLM_Road::ask() does it for an app.
	 * What a caller forgot is taken out here (nobody_in()) and does not come back.
	 *
	 * @param array  $messages     Chat messages.
	 * @param float  $temperature  Sampling temperature (always sent).
	 * @param array  $extra_params Optional: thinking_budget|thinking_level|output_effort|web_search|_budget_s|_no_failover|_caller|_role|_coded|_counted.
	 * @param string $model        Optional explicit model handle (else the default).
	 * @return array|WP_Error  ['text','status','model','data'] on success; WP_Error on failure.
	 */
	public function request( array $messages, float $temperature = 0.0, array $extra_params = array(), string $model = '' ) {
		$who     = array( 'caller' => (string) ( $extra_params['_caller'] ?? '' ), 'role' => (string) ( $extra_params['_role'] ?? '' ), 'coded' => (int) ( $extra_params['_coded'] ?? 0 ) );
		$counted = ! empty( $extra_params['_counted'] );
		unset( $extra_params['_caller'], $extra_params['_role'], $extra_params['_coded'], $extra_params['_counted'] );
		// ── Resolve then remap: a withdrawn model's handle becomes its successor's,
		// whoever passed it. An empty one resolves through the registry base. ──
		$bot = ( '' !== $model ) ? $model : $this->default_model;
		if ( class_exists( 'ZDZ_Model_Registry' ) ) {
			$bot = ( '' === $bot ) ? ZDZ_Model_Registry::base_model() : ZDZ_Model_Registry::remap( $bot );
		}
		if ( $counted || '' === $bot || '' === trim( $this->api_key ) || ! class_exists( 'ZDZ_LLM_Meter' ) || ! class_exists( 'ZDZ_Core_LLM' ) ) {
			return $this->send_request( $bot, $messages, $temperature, $extra_params );   // counted by its caller, or no call at all
		}
		// ── The month's money and the ledger's row (ZDZ_LLM_Meter): the same budget as the
		//    router's calls. ──
		$wait   = isset( $extra_params['_budget_s'] ) && is_numeric( $extra_params['_budget_s'] ) ? max( 15, (int) $extra_params['_budget_s'] ) : 180;
		$ticket = ZDZ_LLM_Meter::open( $who, $bot, $messages, $wait );
		if ( is_wp_error( $ticket ) ) {
			return $ticket;
		}
		try {
			$result = $this->send_request( $bot, $messages, $temperature, $extra_params );
		} catch ( Throwable $e ) {
			ZDZ_LLM_Meter::close( $ticket, new WP_Error( 'zdz_transport', 'timed out', array( 'status' => 0 ) ) );   // it may have run
			throw $e;
		}
		ZDZ_LLM_Meter::close( $ticket, $result );
		return $result;
	}

	/**
	 * The last look at the words of a call. The callers held back what is private, so it finds nothing; what it does find is
	 * gone, and the log says how many details that were.
	 *
	 * @return array|WP_Error The messages to send; an error when there is nothing to look with: then nothing is sent.
	 */
	private static function nobody_in( array $messages ) {
		$found = 0;
		$look  = static function ( string $words ) use ( &$found ): string {
			$caught = 0;
			$clean  = '' === $words ? '' : ZDZ_Plain_Words::last_look( $words, $caught );
			if ( null === $clean ) {
				throw new RuntimeException( 'no names' );
			}
			$found += $caught;
			return $clean;
		};
		try {
			if ( ! class_exists( 'ZDZ_Plain_Words' ) ) {
				throw new RuntimeException( 'no reader' );
			}
			foreach ( $messages as $i => $m ) {
				$c = is_array( $m ) ? ( $m['content'] ?? '' ) : '';
				if ( is_string( $c ) ) {
					$messages[ $i ]['content'] = $look( $c );
				}
				foreach ( is_array( $c ) ? $c : array() as $j => $p ) {
					if ( is_array( $p ) && is_string( $p['text'] ?? null ) ) {
						$messages[ $i ]['content'][ $j ]['text'] = $look( $p['text'] );
					}
				}
			}
		} catch ( Throwable $e ) {
			return new WP_Error( 'zdz_coder', __( 'Private details can’t be coded right now, so nothing was sent to the Ai.', 'zorderz' ), array( 'status' => 0, 'model' => '' ) );
		}
		if ( $found > 0 ) {
			error_log( '[ZDZ_Core_Poe] the last look took ' . $found . ' private detail(s) out of a question; its caller left them in.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a number only
		}
		return $messages;
	}

	/** request() for a resolved model, uncounted: the checks, the call, its one retry. */
	private function send_request( string $bot, array $messages, float $temperature, array $extra_params ) {
		if ( '' === $bot ) {
			return new WP_Error(
				'zdz_no_model',
				__( 'No Ai model is configured. Set one under Zorderz → Settings.', 'zorderz' ),
				array( 'status' => 0, 'model' => '' )
			);
		}
		if ( '' === trim( $this->api_key ) ) {
			return new WP_Error(
				'zdz_no_key',
				__( 'No Poe API key is set (Zorderz → Credentials).', 'zorderz' ),
				array( 'status' => 0, 'model' => $bot )
			);
		}

		$messages = self::nobody_in( $messages );
		if ( is_wp_error( $messages ) ) {
			return $messages;
		}
		$budget_s = isset( $extra_params['_budget_s'] ) && is_numeric( $extra_params['_budget_s'] ) ? max( 15, (int) $extra_params['_budget_s'] ) : 0;
		$started  = microtime( true );
		$asked    = array( $messages, $extra_params );   // the caller's own, before any web findings are added
		list( $messages, $extra_params ) = $this->web_for( $bot, $messages, $extra_params, $budget_s );
		$body     = $this->build_body( $messages, $temperature, $extra_params, $bot );
		list( $code, $raw, $transport ) = $this->post( $body, $budget_s );
		if ( null === $transport && 404 === $code && class_exists( 'ZDZ_Model_Registry' ) ) {
			ZDZ_Model_Registry::mark_gone( $bot, 'poe' );   // a real 404: not asked again as a fallback for an hour
		}

		// ── A failure another model might not have: retry ONCE, immediately (no
		//    sleep), with the registry-resolved fallback handle. Empty fallback map →
		//    no retry model → surface the error rather than loop. A time-out is
		//    retried only when the caller gave a budget and enough of it is left. A
		//    caller that asked for no failover gets the first answer as it is. ──
		$left = $budget_s > 0 ? $budget_s - ( microtime( true ) - $started ) : 0;
		if ( empty( $extra_params['_no_failover'] ) && class_exists( 'ZDZ_Model_Registry' )
			&& ( null === $transport ? ( $code >= 400 && ZDZ_Model_Registry::fails_over( $code ) ) : $left >= 15 ) ) {
			$fb = ZDZ_Model_Registry::remap( ZDZ_Model_Registry::fallback_for( $bot ) );
			if ( '' !== $fb && $fb !== $bot && ! ZDZ_Model_Registry::is_gone( $fb, 'poe' ) ) {
				// Rebuilt for the fallback: its own web rule (findings already fetched are reused, never asked twice)
				// and its family's knob (build_body re-runs the guard).
				$reuse = $messages !== $asked[0] && ! ZDZ_Model_Registry::web_capable( $fb );
				list( $fb_messages, $fb_extra ) = $reuse ? array( $messages, $extra_params ) : $this->web_for( $fb, $asked[0], $asked[1], $budget_s );
				$retry_body = $this->build_body( $fb_messages, $temperature, $fb_extra, $fb );
				list( $code2, $raw2, $transport2 ) = $this->post( $retry_body, $budget_s > 0 ? (int) max( 15, floor( $left ) ) : 0 );
				if ( null === $transport2 && 404 === $code2 ) {
					ZDZ_Model_Registry::mark_gone( $fb, 'poe' );
				}
				if ( null === $transport2 ) {
					$bot       = $fb;
					$code      = $code2;
					$raw       = $raw2;
					$transport = null;
				}
			}
		}

		if ( null !== $transport ) {
			// Transport failure (DNS / timeout / connection) — no HTTP status.
			return new WP_Error(
				'zdz_transport',
				$transport->get_error_message(),
				array( 'status' => 0, 'model' => $bot )
			);
		}

		$data    = json_decode( $raw, true );
		$content = is_array( $data ) ? (string) ( $data['choices'][0]['message']['content'] ?? '' ) : '';
		if ( '' !== $content ) {
			return array(
				'text'   => $content,
				'status' => $code,
				'model'  => $bot,
				'data'   => is_array( $data ) ? $data : array(),
			);
		}

		// ── No usable content: a WP_Error carrying the HTTP status, with words
		// that say what to check. ──
		$api_msg = '';
		if ( is_array( $data ) && isset( $data['error'] ) ) {
			$api_msg = is_array( $data['error'] ) ? (string) ( $data['error']['message'] ?? '' ) : (string) $data['error'];
		}
		$err_data = array( 'status' => $code, 'model' => $bot, 'body' => substr( (string) $raw, 0, 500 ) );

		if ( 401 === $code || 403 === $code ) {
			return new WP_Error(
				'zdz_auth',
				sprintf( __( 'Poe rejected the API key (HTTP %d). Check it under Zorderz → Credentials.', 'zorderz' ), (int) $code ),
				$err_data
			);
		}
		if ( $code >= 400 ) {
			$msg = ( '' !== $api_msg )
				? sprintf( __( 'Poe returned HTTP %1$d. %2$s', 'zorderz' ), (int) $code, $api_msg )
				: sprintf( __( 'Poe returned HTTP %1$d. Confirm the model "%2$s" is available on your Poe plan.', 'zorderz' ), (int) $code, $bot );
			return new WP_Error( 'zdz_http', $msg, $err_data );
		}
		if ( '' !== $api_msg ) {
			return new WP_Error( 'zdz_api', $api_msg, $err_data );
		}
		return new WP_Error(
			'zdz_empty',
			sprintf( __( 'Empty response from model "%s". Confirm the model name is available on your Poe plan.', 'zorderz' ), $bot ),
			$err_data
		);
	}

	/**
	 * A failure of request() as one code word, for a caller that says it in its own words (the gateway's own sentence can
	 * quote what it was sent, so it never reaches a page). PURE.
	 *
	 *   none    no key or no model is set       key    the key was refused (401, 403)
	 *   budget  the month's Ai budget is used   ledger the spend could not be read, so nothing was sent
	 *   points  the account behind it is empty  busy   a rate limit, or the service is failing (429, 5xx)
	 *   slow    no answer in the time given     net    it could not be reached
	 *   bad     an answer with nothing in it    http   any other refusal
	 *
	 * A rate limit is "busy" whatever its words; the words are read for a time-out and an empty account only.
	 *
	 * @param string $code    the WP_Error's code.
	 * @param int    $status  the HTTP status in its data.
	 * @param string $words   the transport error's message, or the body that came with the status.
	 * @param float  $took    seconds the call took.
	 * @param float  $allowed the most it was given (0: no limit of the caller's own).
	 */
	public static function failure_kind( string $code, int $status, string $words = '', float $took = 0.0, float $allowed = 0.0 ): string {
		$named = array( 'zdz_no_key' => 'none', 'zdz_no_model' => 'none', 'zdz_budget' => 'budget', 'zdz_budget_unread' => 'ledger', 'zdz_coder' => 'coder' );
		if ( isset( $named[ $code ] ) ) {
			return $named[ $code ];
		}
		if ( 'zdz_transport' === $code ) {
			return ( $allowed > 0 && $took >= 0.75 * $allowed ) || preg_match( '/timed? ?out|error 28\b/i', $words ) ? 'slow' : 'net';
		}
		if ( 401 === $status || 403 === $status ) {
			return 'key';
		}
		if ( 429 === $status || 529 === $status || ( $status >= 500 && $status <= 599 ) ) {
			return 'busy';
		}
		if ( 402 === $status || ( $status >= 400 && $status < 500 && preg_match( '/insufficient[^"]{0,40}(?:point|credit|balance|quota|fund)|out of (?:points|credits)|(?:point|credit)s? balance|not enough (?:points|credits)|quota (?:exceeded|exhausted|reached)/i', $words ) ) ) {
			return 'points';
		}
		return $status >= 400 ? 'http' : 'bad';
	}

	/** Said to a model without web search when the call wanted the web and no findings came. */
	public static function no_web_note(): string {
		return 'Note: live web search is not available for this answer. If the question needs current information from the web, say plainly that you could not look it up, and do not invent it.';
	}

	/**
	 * The messages and parameters for $bot when the caller asked for web search. A model that can search keeps
	 * web_search. One that cannot never gets it: the registry's `web` slot is asked for findings on the question
	 * (only when the messages are a short, text-only question, ZDZ_Core_LLM::web_safe(); never business data), and they
	 * go first as a system message; with none, the no-web note does.
	 *
	 * @return array{0:array,1:array} [ messages, extra_params ]
	 */
	private function web_for( string $bot, array $messages, array $extra_params, int $budget_s ): array {
		if ( empty( $extra_params['web_search'] ) || ! class_exists( 'ZDZ_Model_Registry' ) || ZDZ_Model_Registry::web_capable( $bot ) ) {
			return array( $messages, $extra_params );
		}
		unset( $extra_params['web_search'] );
		$found = '';
		$web   = ZDZ_Model_Registry::web_model( $bot, 'poe' );
		if ( '' !== $web && class_exists( 'ZDZ_Core_LLM' ) && ZDZ_Core_LLM::web_safe( $messages ) ) {
			$sys = 'You are the web-research step for another model. Search the web for what the question needs and return '
				. 'concise factual findings with concrete figures and dates, each followed by the exact URL it came from. Say '
				. 'when sources disagree or the web is inconclusive. Never invent a figure or a URL.';
			$q   = '';
			foreach ( $messages as $m ) {
				if ( 'user' === ( $m['role'] ?? '' ) && is_string( $m['content'] ?? null ) ) {
					$q = $m['content'];
				}
			}
			$r = $this->request(
				array( array( 'role' => 'system', 'content' => $sys ), array( 'role' => 'user', 'content' => $q ) ),
				0.2,
				array( 'web_search' => true, '_no_failover' => true, '_budget_s' => $budget_s > 0 ? max( 15, (int) floor( $budget_s / 2 ) ) : 60 ),
				$web
			);
			$found = is_wp_error( $r ) ? '' : trim( (string) ( $r['text'] ?? '' ) );
		}
		$note = '' !== $found
			? "WEB FINDINGS (from a separate web search; first-pass, unverified: cite them as such):\n" . $found
			: self::no_web_note();
		array_unshift( $messages, array( 'role' => 'system', 'content' => $note ) );
		return array( $messages, $extra_params );
	}

	/** The assistant text, or '' on ANY failure. Failures are logged. */
	public function query( array $messages, float $temperature = 0.0, array $extra_params = array(), string $model = '' ): string {
		$result = $this->request( $messages, $temperature, $extra_params, $model );
		if ( is_wp_error( $result ) ) {
			$d = $result->get_error_data();
			error_log( sprintf(
				'[ZDZ_Core_Poe] query failed: %s (model=%s, status=%s)',
				$result->get_error_message(),
				is_array( $d ) ? (string) ( $d['model'] ?? '' ) : '',
				is_array( $d ) ? (string) ( $d['status'] ?? '' ) : ''
			) );
			return '';
		}
		return (string) ( $result['text'] ?? '' );
	}

	/**
	 * Build the request body for a resolved bot. PUBLIC so any batch or
	 * parallel caller builds an identical body. Always sets stream:false and carries
	 * temperature; merges the family's reasoning knob and, separately, web_search when
	 * the caller set it.
	 */
	public function build_body( array $messages, float $temperature, array $extra_params, string $bot ): array {
		$body = array(
			'model'       => $bot,
			'messages'    => $messages,
			'temperature' => $temperature,
			'stream'      => false,
		);
		$body = array_merge( $body, self::enforce_reasoning_family( $bot, $extra_params ) );
		if ( ! empty( $extra_params['web_search'] ) ) {
			$body['web_search'] = true;
		}
		return $body;
	}

	/**
	 * The reasoning knob for a model. PURE — returns ONLY the knob to merge.
	 *
	 * A "family" is a rule given on the `zdz_reasoning_families` filter: which
	 * lower-cased substrings of a handle identify it, and which reasoning parameter
	 * it accepts. The rules come from a connections/model-roster pack, in order:
	 *
	 *   array(
	 *     'match'       => string|string[],  // ALL lower-cased substrings must be in the id
	 *     'knob'        => string,           // the parameter name this family accepts
	 *     'from_budget' => mixed,            // value to emit when the caller passes a
	 *                                        //   thinking_budget>0 and the knob is
	 *                                        //   NOT itself a budget (e.g. a level string);
	 *                                        //   'passthrough' emits the caller's int
	 *     'from_level'  => array,            // array('none'=>..,'low'=>..,'high'=>..) mapping
	 *                                        //   a caller thinking_level to this knob's value
	 *   )
	 *
	 * Resolution, in order:
	 *   (1) the caller already speaks this family's native knob → pass it through;
	 *   (2) a thinking_budget>0 → TRANSLATE it (never drop);
	 *   (3) a thinking_level → translate via the family's level map;
	 *   (4) otherwise send NOTHING.
	 * When no rule matches (no pack, or the id is unknown) → send NOTHING: the safe
	 * default that never 400s and never under-thinks without a word.
	 *
	 * @return array the reasoning-knob subset (web_search is merged by build_body()).
	 */
	public static function enforce_reasoning_family( string $model, array $extra ): array {
		$rules = apply_filters( 'zdz_reasoning_families', array() );
		if ( ! is_array( $rules ) || empty( $rules ) ) {
			return array();
		}
		$id = strtolower( $model );

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) || empty( $rule['knob'] ) ) {
				continue;
			}
			$needles = (array) ( $rule['match'] ?? array() );
			if ( empty( $needles ) ) {
				continue;
			}
			$matched = true;
			foreach ( $needles as $needle ) {
				$needle = strtolower( (string) $needle );
				if ( '' === $needle || false === strpos( $id, $needle ) ) {
					$matched = false;
					break;
				}
			}
			if ( ! $matched ) {
				continue;
			}

			$knob = (string) $rule['knob'];

			// (1) Caller already speaks this family's native knob → passthrough.
			if ( array_key_exists( $knob, $extra ) && '' !== (string) $extra[ $knob ] ) {
				return array( $knob => $extra[ $knob ] );
			}
			// (2) thinking_budget → translate, never drop.
			if ( isset( $extra['thinking_budget'] ) && (int) $extra['thinking_budget'] > 0 ) {
				if ( 'thinking_budget' === $knob || ( isset( $rule['from_budget'] ) && 'passthrough' === $rule['from_budget'] ) ) {
					return array( $knob => (int) $extra['thinking_budget'] );
				}
				if ( array_key_exists( 'from_budget', $rule ) && null !== $rule['from_budget'] ) {
					return array( $knob => $rule['from_budget'] );
				}
			}
			// (3) thinking_level → translate via the family's level map.
			if ( isset( $extra['thinking_level'] ) && '' !== (string) $extra['thinking_level'] ) {
				$lvl = strtolower( (string) $extra['thinking_level'] );
				$map = ( isset( $rule['from_level'] ) && is_array( $rule['from_level'] ) ) ? $rule['from_level'] : array();
				if ( array_key_exists( $lvl, $map ) ) {
					return array( $knob => $map[ $lvl ] );
				}
				if ( 'thinking_level' === $knob ) {
					return array( $knob => $lvl ); // native level knob, no remap needed
				}
			}
			// (4) Caller asked for nothing → send nothing.
			return array();
		}
		return array();
	}

	/**
	 * One POST. Returns list( int $code, string $raw, WP_Error|null $transport_error ).
	 * A transport error (WP_Error from wp_remote_post) yields code 0 + a null body.
	 * $budget_s > 0 caps the wait at the caller's own time budget. Protected so a suite can script the answers.
	 */
	protected function post( array $body, int $budget_s = 0 ): array {
		$timeout = self::timeout_for( $body );
		if ( $budget_s > 0 ) {
			$timeout = min( $timeout, $budget_s );
		}
		$args = array(
			'timeout' => $timeout,
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( $body ),
		);
		$response = wp_remote_post( $this->endpoint, $args );
		if ( is_wp_error( $response ) ) {
			return array( 0, '', $response );
		}
		return array(
			(int) wp_remote_retrieve_response_code( $response ),
			(string) wp_remote_retrieve_body( $response ),
			null,
		);
	}

	/** Longer timeout when a reasoning knob signals deep thinking, a little longer with a picture, else the base. */
	private static function timeout_for( array $body ): int {
		$deep = false;
		if ( isset( $body['thinking_budget'] ) && (int) $body['thinking_budget'] > 0 ) {
			$deep = true;
		} elseif ( isset( $body['thinking_level'] ) && 'high' === strtolower( (string) $body['thinking_level'] ) ) {
			$deep = true;
		} elseif ( isset( $body['output_effort'] ) && in_array( strtolower( (string) $body['output_effort'] ), array( 'high', 'max' ), true ) ) {
			$deep = true;
		}
		if ( $deep ) {
			return 180;
		}
		foreach ( (array) ( $body['messages'] ?? array() ) as $m ) {
			if ( is_array( $m['content'] ?? null ) && array_diff( array_column( $m['content'], 'type' ), array( 'text' ) ) ) {
				return 120;   // a picture takes longer to read than words
			}
		}
		return 90;
	}

	/**
	 * Extract a JSON object/array from a model reply. Each branch guards with
	 * is_array() so a decoded SCALAR (e.g. "5") is never returned as success.
	 */
	public function parse_llm_json( string $response ): ?array {
		if ( preg_match( '/```json\s*(.*?)\s*```/s', $response, $m ) ) {
			$d = json_decode( $m[1], true );
			return is_array( $d ) ? $d : null;
		}
		if ( preg_match( '/\{.*\}/s', $response, $m ) ) {
			$d = json_decode( $m[0], true );
			return is_array( $d ) ? $d : null;
		}
		if ( preg_match( '/\[.*\]/s', $response, $m ) ) {
			$d = json_decode( $m[0], true );
			return is_array( $d ) ? $d : null;
		}
		return null;
	}
}
