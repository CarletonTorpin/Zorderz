<?php
/**
 * ZANA_Chat — one chat turn, wired through the Core services.
 *
 * The flow, in order:
 *
 *   1. the shared device is refused before anything is stored; where an administrator lets it ask, its turn is a small one
 *      of its own, from a short list of sources and nothing below this line (ZANA_Shared_Device, shared_turn());
 *   2. the person's message is saved as typed;
 *   3. a Privacy View code in it is answered or read before anything else (ZANA_Pseudonym_Route): never searched for;
 *   4. a widget block shared into the chat ("Ask chat about this") is checked again on the server with the kernel's
 *      rules (ZDZ_Ask_Context::rescrub) -- the page's preview is a convenience, this is the check that counts;
 *   5. classify the turn (cheap, deterministic) → a category + signals for rule selection;
 *   6. a narrow question one app answers is answered by that app, by rule, and the model is never asked (ZANA_Routes:
 *      a website page, the person's hours, a route plan, who can do a kind of work, the person's own mail);
 *   7. assemble the instructions (ZANA_Prompt_Builder — one author, plus the turn's extras from ZANA_Routes: "About
 *      you", the business's facts, Charts, email drafting, direct messages) and the turn's DATA from whatever
 *      connectors are bound (`zdz_analytics_data_context`), fenced with the platform's data fence;
 *   8. ask the model through the platform's Ai router (ZANA_LLM_Client → ZDZ_Core_LLM::ask): customer details are coded
 *      before anything leaves, and the answer comes back decoded for the person who asked. For a question about figures
 *      the quick model says first which charts or records to read (ZANA_Turn_Planner). When the model asks Charts
 *      for figures first, the charts run and it is asked once more, with their rows (ZANA_Charts_Tool); when it asks
 *      to read the business's records first, the lookups run and it is asked once more, with the lines and jobs
 *      (ZANA_Records). A call over its cost limit is asked once more with its data cut to fit, and the answer says
 *      part of the data was left out (ZANA_Data_Fit);
 *   9. math written as LaTeX becomes plain text (ZANA_Plain_Math);
 *  10. an action the model asked for becomes an app's answer, a refusal, or a Confirm card (ZANA_Actions) -- never a
 *      write; library links become real, a message draft is held for Send, access codes are cut (ZANA_Routes);
 *  11. the answer passes the SINGLE outbound gate (ZDZ_Answer_Authority::gate, channel 'chat') so it states facts only;
 *      when its billing figures came from an old copy because the billing system could not be read, the server prints one
 *      line under it that says how old they are (ZANA_Copy_Age), here and under an answer worked out by rule;
 *  12. the answer is saved, a "remember that I…" request is handled, and the turn's timings are kept.
 *
 * Fail loudly, never silently: a model or configuration error returns an honest sentence -- never a made-up answer,
 * never a bare zero.
 *
 * This method is the ONE turn implementation. It runs unchanged whether the REST route calls it, the admin-ajax road
 * calls it, or ZANA_Background runs it from a loopback for a slow turn. The async wrapper only changes WHERE it runs.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zana-answer-check.php';

class ZANA_Chat {

	/** How many prior turns to include as history. */
	const HISTORY_TURNS = 12;

	/** Seconds the answer must arrive in (the background runner and the browser wait longer than this). */
	const BUDGET_S = 150;

	/**
	 * Run one turn. Returns a structured result the REST layer serialises.
	 *
	 * @param int    $user_id
	 * @param int    $session_id 0 to start a new session.
	 * @param string $message
	 * @param array  $opts       { history: the earlier turns to read in place of this chat's own (a reply in a Messages
	 *                           thread reads the thread: ZANA_PV_DM_Agent). Only this app's own code passes it. }
	 * @return array {ok, session_id, answer, tier, verdict, error?}
	 */
	public static function send( int $user_id, int $session_id, string $message, array $opts = array() ): array {
		try {
			return self::turn( $user_id, $session_id, $message, $opts );
		} finally {
			if ( class_exists( 'ZANA_Copy_Age' ) ) {
				ZANA_Copy_Age::end();   // nothing after the turn may read an old copy
			}
			ZANA_Answer_Check::end();
		}
	}

	/** A question as it is kept and read by a model: without tags, and an access code the person typed is cut (ZANA_Sealed). */
	public static function as_kept( string $message ): string {
		$message = trim( wp_strip_all_tags( $message ) );
		return '' !== $message && class_exists( 'ZANA_Sealed' ) ? (string) ZANA_Sealed::cut( $message ) : $message;
	}

	private static function turn( int $user_id, int $session_id, string $message, array $opts ): array {
		$started = microtime( true );
		$message = self::as_kept( $message );
		if ( '' === $message ) {
			return array( 'ok' => false, 'error' => __( 'Empty message.', 'zorderz' ) );
		}

		if ( ZANA_LLM_Client::is_shared_device( $user_id ) ) {
			if ( class_exists( 'ZANA_Shared_Device' ) && ZANA_Shared_Device::serves( $user_id ) ) {
				return self::shared_turn( $user_id, $message, $started );
			}
			// As it ships the shared device has no chat: say so, store nothing.
			return self::fail( 0, __( 'The assistant is not available on the shared device.', 'zorderz' ) );
		}
		if ( class_exists( 'ZANA_Agg_Lane' ) && ZANA_Agg_Lane::floor( $user_id ) ) {
			return self::fail( 0, ZANA_Agg_Lane::REFUSAL );   // totals only: Charts answers its own request (ZANA_Agg_Lane::send()); no turn is ever run for it
		}
		$pv = class_exists( 'ZANA_Pseudonym_Route' ) && ZANA_Pseudonym_Route::is_on( $user_id );
		// The notes the assistant keeps for a Messages thread are not a chat to write in: only its own reply adds to them.
		if ( $session_id > 0 && class_exists( 'ZANA_PV_DM_Agent' ) && ZANA_PV_DM_Agent::closed_to( $session_id ) ) {
			return self::fail( 0, __( 'These are notes for a Messages thread; ask in a chat.', 'zorderz' ) );
		}

		// ── The screen is shown to a customer: no app, record, figure, or change; its own short instructions ──
		if ( class_exists( 'ZANA_Customer_View' ) ) {
			if ( ! $pv && ! isset( $opts['history'] ) && ZANA_Customer_View::is_word( $message ) ) {
				ZANA_Customer_View::set( $user_id, ! ZANA_Customer_View::on( $user_id ) );
				return array( 'ok' => true, 'session_id' => 0, 'answer' => ZANA_Customer_View::said( $user_id ), 'tier' => 'confirmed', 'verdict' => 'ok', 'route' => 'customer_view' );
			}
			if ( ZANA_Customer_View::on( $user_id ) ) {
				return self::customer_turn( $user_id, $session_id, $message, $started );
			}
		}

		$session_id = self::ensure_session( $user_id, $session_id, $message );
		$history    = isset( $opts['history'] ) && is_array( $opts['history'] ) ? $opts['history'] : self::history( $session_id, $user_id );   // before this turn's message is saved
		self::store_message( $session_id, $user_id, 'user', $message, 'confirmed', 'ok' );
		if ( class_exists( 'ZANA_Background' ) ) {
			ZANA_Background::in_chat( $session_id );
		}

		// ── Files with the question, or of one just before it: their words are read here and given to the model as data (ZANA_Attach) ──
		$read0  = microtime( true );
		$files  = class_exists( 'ZANA_Attach' ) ? ZANA_Attach::turn( $user_id, $session_id, $message, (int) ( self::BUDGET_S / 2 ), $history ) : array( 'on' => false, 'new' => false, 'rule' => '', 'usd' => 0.0 );
		$typed  = class_exists( 'ZANA_Attach' ) ? ZANA_Attach::unmark( $message ) : $message;
		$read_s = microtime( true ) - $read0;

		// ── Deep research (BEGIN): a message that asks for a run, or presses one of its buttons, is answered by the run's card ──
		$research = class_exists( 'ZANA_Research' ) ? ( $files['new'] ? ZANA_Research::with_files( $user_id, $typed ) : ZANA_Research::turn( $user_id, $session_id, $message, $history ) ) : null;
		if ( is_array( $research ) && isset( $research['answer'] ) ) {
			self::store_message( $session_id, $user_id, 'assistant', (string) $research['answer'], 'confirmed', 'ok' );
			self::touch_session( $session_id );
			self::timing( $session_id, $started, 'research', 'ok', 'route' );
			return array( 'ok' => true, 'session_id' => $session_id, 'answer' => (string) $research['answer'], 'tier' => 'confirmed', 'verdict' => 'ok', 'route' => 'research' );
		}
		// ── Deep research (END) ──

		// What this turn may read of an old copy while the billing system cannot be read, and what the chat read of one before.
		$aged = class_exists( 'ZANA_Copy_Age' );
		if ( $aged ) {
			ZANA_Copy_Age::begin( $message, $history, ! isset( $opts['history'] ) && count( $history ) >= 2 * self::HISTORY_TURNS ? static function () use ( $session_id, $user_id ): bool { return self::older_line( $session_id, $user_id ); } : null );
		}

		// ── A Privacy View code: read it as what it stands for (this chat's own answers only), or answer it ──
		$for_model = $files['on'] ? ZANA_Attach::said( $message ) : $message;
		if ( class_exists( 'ZANA_Pseudonym_Route' ) && ZANA_Pseudonym_Route::find( $message ) ) {
			$sw = $pv ? ZANA_Pseudonym_Route::swap( $message, $user_id, $history, $session_id ) : null;
			if ( null !== $sw ) {
				$for_model = $sw;
			} else {
				$reply = ZANA_Pseudonym_Route::answer( $message, $user_id );
				if ( null !== $reply ) {
					self::store_message( $session_id, $user_id, 'assistant', $reply, 'confirmed', 'ok' );
					self::touch_session( $session_id );
					self::timing( $session_id, $started, 'privacy view code', 'ok', 'route' );
					return array( 'ok' => true, 'session_id' => $session_id, 'answer' => $reply, 'tier' => 'confirmed', 'verdict' => 'ok', 'route' => 'privacy_view_code' );
				}
			}
		}
		if ( class_exists( 'ZANA_Pseudonym_Route' ) ) {
			$history = ZANA_Pseudonym_Route::swap_history( $history, $user_id, $session_id );
		}

		// ── A widget block shared into the chat, checked again here (and in earlier messages) ──
		$for_model = self::rescrub_blocks( $for_model );
		foreach ( $history as $i => $h ) {
			if ( 'user' === $h['role'] ) {
				$history[ $i ]['content'] = self::rescrub_blocks( (string) $h['content'] );
			}
		}

		// "yes" to the chat's own "Did you mean …?" is the question before it, with that name
		$for_model               = class_exists( 'ZANA_Customer_Block' ) ? ZANA_Customer_Block::resume( $for_model, $history ) ?? $for_model : $for_model;
		$context                 = self::classify( class_exists( 'ZANA_Attach' ) ? ZANA_Attach::without_names( $for_model ) : $for_model );   // "their website.html" asks for no search
		$context['is_kiosk']     = false;
		$context['privacy_view'] = $pv;

		// ── A narrow question one app answers is answered by that app; the model is never asked (ZANA_Routes) ──
		$route = class_exists( 'ZANA_Routes' )
			? ZANA_Routes::before_model( $user_id, $for_model, $history, array(
				'privacy_view'    => $pv,
				'customer_lookup' => 'customer_lookup' === $context['category'],
				'session_id'      => $session_id,
				'files'           => $files['on'],
			) )
			: array( 'answer' => null, 'kind' => '', 'plan' => array() );
		if ( self::stopped() ) {
			return self::stop_here( $session_id, $user_id, $started );
		}
		if ( null !== $route['answer'] ) {
			$answer = class_exists( 'ZANA_Sealed' ) ? (string) ZANA_Sealed::cut( (string) $route['answer'] ) : (string) $route['answer'];
			if ( is_array( $research ) && ! empty( $research['banner'] ) ) {
				$answer = ZANA_Research::banner( (string) $research['banner'] ) . $answer;   // deep research was asked for by name and did not run: said on top
			}
			$answer = $aged ? ZANA_Copy_Age::finish( $answer ) : $answer;
			self::store_message( $session_id, $user_id, 'assistant', $answer, 'confirmed', 'ok' );
			self::touch_session( $session_id );
			self::after_turn( $user_id, $message, $session_id );
			self::timing( $session_id, $started, (string) $route['kind'], empty( $route['failed'] ) ? 'ok' : 'failed', 'route' );
			$said = array( 'ok' => true, 'session_id' => $session_id, 'answer' => $answer, 'tier' => 'confirmed', 'verdict' => 'ok', 'route' => (string) $route['kind'] );
			return empty( $route['instant'] ) ? $said : $said + array( 'instant' => true );
		}
		// ── One email of the person's own, answered as a draft: its own turn, with no earlier turn and no general data ──
		if ( class_exists( 'ZANA_Mail_Reply_Route' ) && ZANA_Mail_Reply_Route::is_turn( (array) $route['plan'] ) ) {
			$mr = ZANA_Mail_Reply_Route::answer( $user_id, $for_model, $context, (array) $route['plan'] );
			if ( empty( $mr['ok'] ) ) {
				self::timing( $session_id, $started, 'mail_reply', 'failed', 'model', array( 'model_ms' => (int) $mr['model_ms'] ) );
				return self::fail( $session_id, '' !== (string) $mr['error'] ? (string) $mr['error'] : __( 'I couldn\'t reach the assistant just now. Please try again.', 'zorderz' ) );
			}
			self::store_message( $session_id, $user_id, 'assistant', (string) $mr['answer'], (string) $mr['tier'], (string) $mr['verdict'] );
			self::touch_session( $session_id );
			self::after_turn( $user_id, $message, $session_id );
			self::timing( $session_id, $started, 'mail_reply', 'ok', (string) $mr['how'], (array) $mr['numbers'] + array( 'model_ms' => (int) $mr['model_ms'], 'cut_off' => ! empty( $mr['cut_off'] ) ) );
			return array( 'ok' => true, 'session_id' => (int) $session_id, 'answer' => (string) $mr['answer'], 'tier' => (string) $mr['tier'], 'verdict' => (string) $mr['verdict'], 'route' => 'mail_reply', 'cut_off' => ! empty( $mr['cut_off'] ) );
		}
		// An app's answer shown on an earlier turn reaches the model only as its title and a note.
		if ( class_exists( 'ZANA_App_Reads' ) ) {
			$history = ZANA_App_Reads::for_models( $history );
		}
		$history = $aged ? ZANA_Copy_Age::history( $history ) : $history;
		$web    = ! empty( $context['signals']['web'] );   // the search gets the question alone, never a file or its name
		$vocab  = ( ! $web && class_exists( 'ZANA_Charts_Tool' ) && ZANA_Charts_Tool::available( $user_id ) ) ? ZANA_Charts_Tool::vocab( $user_id ) : array();
		$waits  = $aged && $vocab && ZANA_Copy_Age::feeds_wait( false );   // Charts and the records are fed by the copy: no old figure where it may not answer
		$vocab  = $waits ? array() : $vocab;
		$flags  = array( 'charts_vocab' => $vocab, 'privacy_view' => $pv, 'web' => $web, 'email_task' => ! empty( $route['plan']['email_task'] ) );

		// What the answer will be written from is noted from here on, for the outbound gate (ZANA_Answer_Check).
		ZANA_Answer_Check::begin( $for_model, $history, array( 'uid' => $user_id, 'writing' => $flags['email_task'], 'web' => $web ) );

		// A correction typed about the draft the last answer showed is how this person writes (ZANA_Style_Memory).
		if ( class_exists( 'ZANA_Style_Memory' ) ) {
			ZANA_Style_Memory::note_correction( $user_id, $typed, $history );
		}

		// ── Assemble the instructions (one author) and the turn's data ──
		$system = ZANA_Prompt_Builder::build( $user_id, $context );
		if ( class_exists( 'ZANA_Routes' ) ) {
			$extra = ZANA_Routes::extras( $user_id, $for_model, $history, (array) $route['plan'], $flags );
			if ( $extra ) {
				$system .= "\n\n" . implode( "\n\n", $extra );
			}
		}
		// ── The business's own records (ZANA_Records): the tool for someone Charts lets see line items; a name written two
		// ways. Never with a web search or on a turn that answers one received e-mail (what those read is not the business's) ──
		$rec_ctx = array( 'web' => $web || $waits, 'mail_reply' => ! empty( $route['plan']['mail_reply_turn'] ) || ! empty( $route['plan']['mail_reply'] ) );
		$rec     = class_exists( 'ZANA_Records' ) ? ZANA_Records::begin_turn( $user_id, $for_model, $vocab, $rec_ctx ) : array( 'on' => false, 'system' => '' );
		$system  = '' !== $rec['system'] ? $system . "\n\n" . $rec['system'] : $system;
		$data   = apply_filters(
			'zdz_analytics_data_context',
			array(
				'text'                    => '',
				'verified_figures'        => array(),
				'allowed_fallback_claims' => array(),
				'sor_outcomes'            => array(),
			),
			$for_model,
			$user_id,
			$context + array( 'history' => $history )
		);
		$data   = is_array( $data ) ? $data : array();
		$fenced = ! empty( $data['text'] ) ? ZANA_Markers::fence( (string) $data['text'] ) : '';
		$beside = $files['on'] && '' !== $files['block'] ? ZANA_Markers::fence( $files['block'] ) : '';
		$system = '' !== $files['rule'] ? $system . "\n\n" . $files['rule'] : $system;
		ZANA_Answer_Check::file( $beside, '' !== $beside ? ZANA_Attach::figures( $files['block'] ) : array() );

		$messages = array( array( 'role' => 'system', 'content' => $system ) );
		if ( '' !== $fenced ) {
			$messages[] = array( 'role' => 'system', 'content' => $fenced );
		}
		if ( '' !== $beside ) {
			$messages[] = array( 'role' => 'system', 'content' => $beside );
		}
		foreach ( $history as $h ) {
			$messages[] = $h;
		}
		$messages[] = array( 'role' => 'user', 'content' => $for_model );
		$messages   = $aged ? ZANA_Copy_Age::beside_pay( $messages ) : $messages;   // old figures, and an earlier question about pay

		// ── The model, through the platform's Ai router ──
		$client = new ZANA_LLM_Client( $user_id );
		if ( class_exists( 'ZANA_Live_Answer' ) ) {
			$client->on_text = ZANA_Live_Answer::reader( $user_id, array( 'privacy_view' => $pv, 'data' => $data ) );   // shown as it is written, on a turn that runs in the background
		}
		$model0 = microtime( true ) - $read_s;   // reading a picture came out of the same time
		// a question about figures: the quick model names the charts or records to read first; with no plan the answer model decides, as below
		$planned = class_exists( 'ZANA_Turn_Planner' ) ? ZANA_Turn_Planner::requests( $client, $for_model, $history, $vocab, ! empty( $rec['on'] ), $flags ) : '';
		$r       = '' !== $planned ? array( 'ok' => true, 'text' => $planned ) : $client->chat( $messages, array(
			'budget_s' => self::BUDGET_S - (int) ( microtime( true ) - $model0 ),
			'web'      => $web,
		) );
		if ( empty( $r['ok'] ) ) {
			if ( self::stopped() ) {
				return self::stop_here( $session_id, $user_id, $started, 'model', array( 'model_ms' => (int) round( ( microtime( true ) - $model0 ) * 1000 ) ) );
			}
			self::timing( $session_id, $started, (string) $context['category'], 'failed', 'model', array( 'model_ms' => (int) round( ( microtime( true ) - $model0 ) * 1000 ) ) );
			return self::fail( $session_id, (string) ( $r['error'] ?? __( 'I couldn\'t reach the assistant just now. Please try again.', 'zorderz' ) ) );
		}
		$raw  = (string) $r['text'];
		$how  = 'model' . ( class_exists( 'ZANA_Copy_First' ) ? ZANA_Copy_First::how_tag() : '' );   // figures from the site's copy, or read live
		$cost = array( 'usd' => (float) ( $client->last_numbers['usd'] ?? 0 ) + (float) $files['usd'], 'model' => (string) ( $client->last_numbers['model'] ?? '' ) );

		// ── ... and asked again now that the model wants one: while the billing system cannot be read, what the copy may not answer waits ──
		if ( $aged && ( ( $vocab && ZANA_Charts_Tool::requests_in( $raw ) ) || ( $rec['on'] && ZANA_Records::requests_in( $raw ) ) ) ) {
			if ( ZANA_Copy_Age::feeds_wait() ) {
				$raw                   = ZANA_Copy_Age::waits_answer( $raw );
				$vocab                 = array();
				$flags['charts_vocab'] = array();
				$rec['on']             = false;
			} else {
				$messages = ZANA_Copy_Age::beside_pay( $messages, true );   // now it is known whether what they give is old
			}
		}

		// ── The business's own records: the model asked to read invoice lines or job lists first; they are read as the
		// person asking, and it answers from them (chart requests written beside them run in the same round) ──
		$rec_round = $rec['on'] ? ZANA_Records::round( $client, $messages, $raw, $user_id, $vocab, self::BUDGET_S - (int) ( microtime( true ) - $model0 ) ) : null;
		if ( null !== $rec_round ) {
			if ( empty( $rec_round['ok'] ) ) {
				if ( self::stopped() ) {
					return self::stop_here( $session_id, $user_id, $started, (string) $rec_round['how'], array( 'model_ms' => (int) round( ( microtime( true ) - $model0 ) * 1000 ) ) );
				}
				self::timing( $session_id, $started, (string) $context['category'], 'failed', (string) $rec_round['how'], array( 'model_ms' => (int) round( ( microtime( true ) - $model0 ) * 1000 ) ) );
				return self::fail( $session_id, (string) $rec_round['error'] );
			}
			$raw          = (string) $rec_round['text'];
			$how          = (string) $rec_round['how'];
			$cost['usd'] += (float) $rec_round['usd'];
			foreach ( (array) $rec_round['verified'] as $vf ) {
				$data['verified_figures'][] = $vf;
			}
			ZANA_Answer_Check::read( ZANA_Records::block() );
			ZANA_Answer_Check::read( class_exists( 'ZANA_Charts_Tool' ) ? ZANA_Charts_Tool::block() : '' );
		}

		// ── Charts as the calculator: the model asked for charts first; they run, and it answers from their rows ──
		if ( null === $rec_round && $vocab && ZANA_Charts_Tool::only_requests( $raw ) ) {
			ZANA_Charts_Tool::run_specs( ZANA_Charts_Tool::requests_in( $raw ), $user_id, $vocab, 'plan' );
			$messages[] = array( 'role' => 'assistant', 'content' => $raw );
			$messages[] = array( 'role' => 'system', 'content' => ZANA_Markers::fence( ZANA_Charts_Tool::block() ) );
			$messages[] = array( 'role' => 'user', 'content' => __( 'Now answer my question from the CHARTS RESULTS above.', 'zorderz' ) );
			$r2 = $client->chat( $messages, array( 'budget_s' => max( 30, self::BUDGET_S - (int) ( microtime( true ) - $model0 ) ) ) );
			if ( ! empty( $r2['ok'] ) ) {
				$raw = (string) $r2['text'];
				$cost['usd'] += (float) ( $client->last_numbers['usd'] ?? 0 );
			}
			// a failed second call leaves the chart blocks, which are drawn as tables below
			$how = 'model+charts';
			ZANA_Answer_Check::read( ZANA_Charts_Tool::block() );
			foreach ( ZANA_Charts_Tool::verified_figures() as $vf ) {
				$data['verified_figures'][] = $vf;
			}
		}
		if ( class_exists( 'ZANA_Records' ) ) {
			$raw = ZANA_Records::strip_requests( $raw, ! empty( $rec['on'] ) );   // a records request left in an answer is never run or shown
		}
		// ── A second model compares the answer with its data, where the business turned that on; it may be written once more ──
		if ( class_exists( 'ZANA_Second_Look' ) && ! self::stopped() ) {
			list( $raw, $usd ) = ZANA_Second_Look::at( $client, $messages, $raw, array( 'question' => $for_model, 'history' => $history, 'data' => $data, 'left_s' => self::BUDGET_S - (int) ( microtime( true ) - $model0 ) ) );
			$cost['usd']      += $usd;
			if ( class_exists( 'ZANA_Records' ) ) {
				$raw = ZANA_Records::strip_requests( $raw, ! empty( $rec['on'] ) );
			}
		}
		if ( class_exists( 'ZANA_Data_Fit' ) && $client->data_cut > 0 ) {
			$raw = ZANA_Data_Fit::said( $raw, (int) $client->data_cut );   // data left out to fit one call's cost limit: said under the answer
		}
		if ( $files['on'] ) {
			$raw = ZANA_Attach::note( $raw, $files );
		}
		$model_ms = (int) round( ( microtime( true ) - $model0 ) * 1000 );
		if ( class_exists( 'ZANA_Turn_Planner' ) ) {
			list( $how, $cost ) = ZANA_Turn_Planner::record( $how, $cost, '' !== $planned, $client );
		}

		// ── Stopped by the person: what the answer asked for is not run, and nothing of it is kept but what they saw ──
		if ( self::stopped() ) {
			return self::stop_here( $session_id, $user_id, $started, $how, $cost + array( 'model_ms' => $model_ms ) );
		}

		// ── Plain-text math, then the actions the model asked for, then no protocol token reaches a person ──
		$raw = ZANA_Plain_Math::apply( $raw );
		$raw = ZANA_Actions::process( $raw, array(
			'user_id'      => $user_id,
			'session_id'   => $session_id,
			'is_kiosk'     => false,
			'privacy_view' => $pv,
			'sources'      => array( $fenced, $beside, $message, $for_model ),
			'message'      => $for_model,
		) );
		$raw = ZANA_Markers::strip( $raw );
		if ( class_exists( 'ZANA_Routes' ) ) {
			$raw = ZANA_Routes::after_model( $raw, $user_id, $session_id, $flags + array( 'data_text' => $aged ? ZANA_Copy_Age::data_text( $data ) : '' ) );
		}

		// ── The single outbound gate ──
		$gated = array( 'verdict' => 'ok', 'text' => $raw );
		if ( class_exists( 'ZDZ_Answer_Authority' ) ) {
			$gated = ZDZ_Answer_Authority::gate(
				array(
					'channel' => 'chat',
					'text'    => $raw,
					'context' => ZANA_Answer_Check::context( $raw, $data ),
				)
			);
		}

		$answer  = (string) $gated['text'];
		if ( class_exists( 'ZANA_Routes' ) ) {
			$answer = ZANA_Routes::finish( $answer, $flags );   // the server's chart buttons and the web note, after the gate
		}
		if ( class_exists( 'ZANA_Research' ) ) {
			// deep research: a token a model wrote is taken out, a run that did not start is said on top, "Go deeper" is offered
			$answer = ZANA_Research::after_answer( $answer, $user_id, $message, array( 'note' => $research, 'email_task' => ! empty( $flags['email_task'] ), 'privacy_view' => $pv, 'files' => $files['on'] ) );
		}
		$verdict = (string) ( $gated['verdict'] ?? 'ok' );
		if ( 'refuse' !== $verdict && class_exists( 'ZANA_Second_Look' ) ) {
			$answer = ZANA_Second_Look::finish( $answer );
		}
		if ( 'refuse' !== $verdict && 'length' === $client->last_finish_reason() ) {
			$answer = rtrim( $answer ) . "\n\n" . __( 'The answer stops here because it ran out of room. Ask for the rest, or for one part of it.', 'zorderz' );
		}
		if ( $aged && 'refuse' !== $verdict ) {
			$answer = ZANA_Copy_Age::finish( $answer, ZANA_Copy_Age::data_text( $data ) );   // last: after every check, and whole under an answer that was cut off
		}
		// The turn is at best DERIVED unless a system of record backed the figures.
		$tier = empty( $data['verified_figures'] ) ? 'unknown' : 'derived';
		if ( class_exists( 'ZDZ_Answer_Authority' ) ) {
			$tier = empty( $data['verified_figures'] ) ? ZDZ_Answer_Authority::TIER_UNKNOWN : ZDZ_Answer_Authority::TIER_DERIVED;
		}

		self::store_message( $session_id, $user_id, 'assistant', $answer, $tier, $verdict );
		self::touch_session( $session_id );
		self::after_turn( $user_id, $message, $session_id );
		self::timing( $session_id, $started, (string) $context['category'], 'ok', $how, $cost + array( 'model_ms' => $model_ms, 'cut_off' => 'length' === $client->last_finish_reason() ) );

		return array(
			'ok'         => true,
			'session_id' => (int) $session_id,
			'answer'     => $answer,
			'tier'       => $tier,
			'verdict'    => $verdict,
			'cut_off'    => 'length' === $client->last_finish_reason(),
		);
	}

	/** A turn on the shared device (ZANA_Shared_Device::answer()), in the one chat that is open there, whichever the page named. Nothing is learned from it, and no app is asked. */
	private static function shared_turn( int $user_id, string $message, float $started ): array {
		$message = class_exists( 'ZANA_Attach' ) ? ZANA_Attach::unmark( $message ) : $message;
		$fence   = '' !== ZANA_Markers::data_start() ? strpos( $message, ZANA_Markers::data_start() ) : false;
		$message = false === $fence ? $message : trim( substr( $message, 0, $fence ) );   // another app's figures, sent along with a question, are not read here
		if ( '' === $message ) {
			return self::fail( 0, ZANA_Shared_Device::closed() );
		}
		$going      = (int) ( ZANA_Shared_Device::chat( $user_id )['id'] ?? 0 );
		$session_id = self::ensure_session( $user_id, $going, $message );
		if ( ! $going ) {
			ZANA_Shared_Device::begun( $session_id );
		}
		$history = self::history( $session_id, $user_id );
		self::store_message( $session_id, $user_id, 'user', $message, 'confirmed', 'ok' );
		$r = ZANA_Shared_Device::answer( $user_id, $message, $history );
		if ( ! $r['ok'] ) {
			self::timing( $session_id, $started, 'shared device', 'failed', $r['route'], $r['cost'] );
			return self::fail( $session_id, '' !== $r['error'] ? $r['error'] : __( 'I couldn\'t reach the assistant just now. Please try again.', 'zorderz' ) );
		}
		self::store_message( $session_id, $user_id, 'assistant', $r['answer'], $r['tier'], $r['verdict'] );
		self::touch_session( $session_id );
		self::timing( $session_id, $started, 'shared device', 'ok', $r['route'], $r['cost'] );
		return array( 'ok' => true, 'session_id' => $session_id, 'answer' => $r['answer'], 'tier' => $r['tier'], 'verdict' => $r['verdict'], 'route' => $r['route'] ) + ( $r['instant'] ? array( 'instant' => true ) : array() );
	}

	/** A turn while customer view is on (ZANA_Customer_View::answer()). Nothing is learned from it. */
	private static function customer_turn( int $user_id, int $session_id, string $message, float $started ): array {
		$message    = class_exists( 'ZANA_Attach' ) ? ZANA_Attach::unmark( $message ) : $message;
		$session_id = self::ensure_session( $user_id, $session_id, $message );
		$history    = self::history( $session_id, $user_id );
		self::store_message( $session_id, $user_id, 'user', $message, 'confirmed', 'ok' );
		if ( class_exists( 'ZANA_Background' ) ) {
			ZANA_Background::in_chat( $session_id );
		}
		$r = ZANA_Customer_View::answer( $user_id, $message, $history, array( 'budget_s' => self::BUDGET_S, 'web' => ! empty( self::classify( $message )['signals']['web'] ) ) );
		if ( self::stopped() ) {
			return self::stop_here( $session_id, $user_id, $started, 'customer view', $r['cost'] );
		}
		if ( ! $r['ok'] ) {
			self::timing( $session_id, $started, 'customer view', 'failed', $r['route'], $r['cost'] );
			return self::fail( $session_id, '' !== $r['error'] ? $r['error'] : __( 'I couldn\'t reach the assistant just now. Please try again.', 'zorderz' ) );
		}
		self::store_message( $session_id, $user_id, 'assistant', $r['answer'], 'unknown', $r['verdict'] );
		self::touch_session( $session_id );
		self::timing( $session_id, $started, 'customer view', 'ok', $r['route'], $r['cost'] );
		return array( 'ok' => true, 'session_id' => $session_id, 'answer' => $r['answer'], 'tier' => 'unknown', 'verdict' => $r['verdict'], 'route' => 'customer_view' );
	}

	private static function stopped(): bool {
		return class_exists( 'ZANA_Background' ) && ZANA_Background::stopped();
	}

	/** A turn its person stopped: the lines they had seen, and that it was stopped, are what the chat keeps of it. */
	private static function stop_here( int $session_id, int $user_id, float $started, string $how = 'route', array $numbers = array() ): array {
		$answer = ZANA_Background::left();
		self::store_message( $session_id, $user_id, 'assistant', $answer, 'unknown', 'ok' );
		self::touch_session( $session_id );
		self::timing( $session_id, $started, 'stopped', 'ok', $how, $numbers );
		return array( 'ok' => true, 'session_id' => $session_id, 'answer' => $answer, 'tier' => 'unknown', 'verdict' => 'ok', 'stopped' => true );
	}

	/**
	 * Every block in a text that opens with the platform's data fence is cleaned again with the kernel's rules
	 * (ZDZ_Ask_Context::rescrub): a page that skipped its preview, an old cached page or a pasted block cannot hand raw
	 * details on. Without the kernel's checker the text stays as it is (the Ai router still codes customer details).
	 */
	public static function rescrub_blocks( string $text ): string {
		$start = ZANA_Markers::data_start();
		$end   = ZANA_Markers::data_end();
		if ( '' === $start || false === strpos( $text, $start ) || ! class_exists( 'ZDZ_Ask_Context' ) || ! method_exists( 'ZDZ_Ask_Context', 'rescrub' ) ) {
			return $text;
		}
		$re  = '/^[^\n]*' . preg_quote( $start, '/' ) . '[^\n]*\n.*?(?:^' . preg_quote( $end, '/' ) . '[ \t]*$|\z)/msu';
		$out = preg_replace_callback( $re, function ( $m ) {
			try {
				$r = ZDZ_Ask_Context::rescrub( (string) $m[0] );
				return is_array( $r ) && isset( $r['text'] ) ? (string) $r['text'] : $m[0];
			} catch ( \Throwable $e ) {
				return '';   // a block that cannot be checked is not passed on
			}
		}, $text );
		return is_string( $out ) ? $out : $text;
	}

	/* ─────────────────────────── Classification ──────────────────────────── */

	/**
	 * Cheap, deterministic classification for rule selection. No model, no network. The category names are generic;
	 * the signals drive which rules fire.
	 */
	public static function classify( string $message ): array {
		$m       = strtolower( $message );
		$signals = array();

		if ( preg_match( '/\b(how many|count|number of|total (?:units|items|jobs))\b/', $m ) ) {
			$signals['asks_count'] = true;
		}
		if ( preg_match( '/\p{Sc}|\b(revenue|paid|amount|price|money|dollars?|margin|invoice total|balance)\b/u', $m ) ) {
			$signals['asks_figure'] = true;
		}
		if ( preg_match( '/\b(vs|versus|compare|compared to|year over year|month over month|last (?:month|year))\b/', $m ) ) {
			$signals['comparison'] = true;
		}
		if ( preg_match( '/\b(email|send|draft|write) (?:an?|the)? ?(?:email|message|note)\b/', $m ) ) {
			$signals['email_intent'] = true;
		}
		if ( preg_match( '/\b(create|update|book|schedule|assign|exclude|mark as)\b/', $m ) ) {
			$signals['write_intent'] = true;
		}
		if ( preg_match( '/\b(search the web|on the web|on the internet|look (?:it )?up online|google (?:it|for)|latest news|their website)\b/', $m ) ) {
			$signals['web'] = true;
		}

		$category = 'general';
		if ( preg_match( '/\b(customer|client|account|property)\b/', $m ) ) {
			$category                       = 'customer_lookup';
			$signals['customer_in_context'] = true;
		} elseif ( preg_match( '/\blead(s)?\b/', $m ) ) {
			$category = 'lead_lookup';
		} elseif ( ! empty( $signals['asks_count'] ) || ! empty( $signals['asks_figure'] ) ) {
			$category = 'metrics';
		}

		return array( 'category' => $category, 'signals' => $signals );
	}

	/* ─────────────────────────── Persistence ─────────────────────────────── */

	/** Is this chat this person's own? */
	public static function owns_session( int $user_id, int $session_id ): bool {
		global $wpdb;
		if ( $user_id <= 0 || $session_id <= 0 ) {
			return false;
		}
		if ( class_exists( 'ZANA_Customer_View' ) && ! ZANA_Customer_View::may_open( $user_id, $session_id ) ) {
			return false;   // a customer looks on: a chat from before is closed
		}
		if ( class_exists( 'ZANA_Shared_Device' ) && ZANA_Shared_Device::is( $user_id ) && ! ZANA_Shared_Device::may_open( $user_id, $session_id ) ) {
			return false;   // the shared device: only the one chat that is open there
		}
		$table = ZANA_DB::sessions_table();
		return $user_id === (int) $wpdb->get_var( $wpdb->prepare( "SELECT user_id FROM {$table} WHERE id = %d", $session_id ) );   // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	private static function ensure_session( int $user_id, int $session_id, string $first_message ): int {
		global $wpdb;
		if ( self::owns_session( $user_id, $session_id ) ) {
			return $session_id;
		}
		$now = current_time( 'mysql' );
		$wpdb->insert(
			ZANA_DB::sessions_table(),
			array(
				'user_id'    => $user_id,
				'title'      => self::title_from( $first_message ),
				'created_at' => $now,
				'updated_at' => $now,
			),
			array( '%d', '%s', '%s', '%s' )
		);
		return (int) $wpdb->insert_id;
	}

	private static function store_message( int $session_id, int $user_id, string $role, string $body, string $tier, string $verdict ): void {
		global $wpdb;
		if ( 'assistant' === $role && '0' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . ZANA_DB::sessions_table() . ' WHERE id = %d', $session_id ) ) ) {   // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the value is bound
			return;   // the chat was deleted while its answer was being written
		}
		$wpdb->insert(
			ZANA_DB::messages_table(),
			array(
				'session_id' => $session_id,
				'user_id'    => $user_id,
				'role'       => $role,
				'body'       => $body,
				'tier'       => $tier,
				'verdict'    => $verdict,
				'created_at' => current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);
	}

	/**
	 * Keep one message in a person's own chat (a new chat when $session_id is not one of theirs), for an answer that
	 * send() does not give (ZANA_Agg_Lane). { session_id, id: the message's }.
	 */
	public static function keep( int $user_id, int $session_id, string $role, string $body, string $tier = 'confirmed', string $verdict = 'ok' ): array {
		global $wpdb;
		$session_id = self::ensure_session( $user_id, $session_id, $body );
		self::store_message( $session_id, $user_id, 'assistant' === $role ? 'assistant' : 'user', $body, $tier, $verdict );
		$id = (int) $wpdb->insert_id;
		self::touch_session( $session_id );
		return array( 'session_id' => $session_id, 'id' => $id );
	}

	private static function touch_session( int $session_id ): void {
		global $wpdb;
		$wpdb->update(
			ZANA_DB::sessions_table(),
			array( 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => $session_id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * A Confirm card after its press: the card's token in the saved answer becomes what happened, so reloading the chat
	 * never brings back a card that looks armed.
	 */
	public static function settle_card( int $session_id, int $user_id, string $action_id, string $note ): void {
		global $wpdb;
		if ( $session_id <= 0 || $user_id <= 0 || ! preg_match( '/^[a-f0-9]{32}$/', $action_id ) ) {
			return;
		}
		$table = ZANA_DB::messages_table();
		$start = '[ZDZ_CONFIRM:' . $action_id;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table's own name
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT id, body FROM {$table} WHERE session_id = %d AND user_id = %d AND role = 'assistant' AND body LIKE %s",
			$session_id,
			$user_id,
			'%' . $wpdb->esc_like( $start ) . '%'
		), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( (array) $rows as $row ) {
			$body = preg_replace_callback( '/\[ZDZ_CONFIRM:' . $action_id . '(?:\|[a-z0-9-]{2,40})?\]/', static function () use ( $note ) {
				return '(' . $note . ')';
			}, (string) $row['body'] );
			if ( is_string( $body ) && $body !== (string) $row['body'] ) {
				$wpdb->update( $table, array( 'body' => $body ), array( 'id' => (int) $row['id'] ), array( '%s' ), array( '%d' ) );
			}
		}
	}

	/** Prior turns for this session, oldest-first, owner-scoped. */
	public static function history( int $session_id, int $user_id ): array {
		global $wpdb;
		if ( $session_id <= 0 ) {
			return array();
		}
		$table = ZANA_DB::messages_table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT role, body FROM {$table} WHERE session_id = %d AND user_id = %d ORDER BY id DESC LIMIT %d",   // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$session_id,
				$user_id,
				self::HISTORY_TURNS * 2
			),
			ARRAY_A
		);
		$rows = array_reverse( (array) $rows );
		$out  = array();
		foreach ( $rows as $r ) {
			$role  = ( 'assistant' === $r['role'] ) ? 'assistant' : 'user';
			$body  = (string) $r['body'];
			if ( 'user' === $role ) {
				$body = class_exists( 'ZANA_Attach' ) ? ZANA_Attach::said( $body ) : $body;
			} else {
				$body = class_exists( 'ZANA_Second_Look' ) ? ZANA_Second_Look::without( $body ) : $body;
			}
			$out[] = array( 'role' => $role, 'content' => $body );
		}
		return $out;
	}

	/** Did an answer of this chat, before the ones history() reads, come from an old copy (its line says so)? Asked for a question about pay. */
	private static function older_line( int $session_id, int $user_id ): bool {
		global $wpdb;
		$table = ZANA_DB::messages_table();
		$rows  = $wpdb->get_col( $wpdb->prepare(
			"SELECT body FROM {$table} WHERE session_id = %d AND user_id = %d AND role = 'assistant' ORDER BY id DESC LIMIT %d OFFSET %d",   // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $table is the chat's own table name with the site's prefix
			$session_id,
			$user_id,
			400,
			max( 0, self::HISTORY_TURNS - 1 )
		) );
		foreach ( (array) $rows as $body ) {
			if ( ZANA_Copy_Age::has_line( (string) $body ) ) {
				return true;
			}
		}
		return false;
	}

	/** This person's chats, a page at a time (ZANA_Chat_List). */
	public static function sessions( int $user_id, int $limit = 30, int $offset = 0 ): array {
		return ZANA_Chat_List::page( $user_id, '', $offset, $limit )['sessions'];
	}

	public static function session_messages( int $session_id, int $user_id ): array {
		global $wpdb;
		if ( class_exists( 'ZANA_Customer_View' ) && ! ZANA_Customer_View::may_open( $user_id, $session_id ) ) {
			return array();
		}
		if ( class_exists( 'ZANA_Shared_Device' ) && ZANA_Shared_Device::is( $user_id ) && ! ZANA_Shared_Device::may_open( $user_id, $session_id ) ) {
			return array();
		}
		$table = ZANA_DB::messages_table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, role, body, tier, verdict, created_at FROM {$table} WHERE session_id = %d AND user_id = %d ORDER BY id ASC",   // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$session_id,
				$user_id
			),
			ARRAY_A
		);
		// The page needs each message's id (a docked direct message is remembered per answer) and its time with the
		// site's offset (a Confirm card older than its hold is drawn as expired, never offered).
		return array_map(
			static fn( $r ) => array(
				'id'         => (int) ( $r['id'] ?? 0 ),
				'role'       => (string) $r['role'],
				'body'       => (string) $r['body'],
				'tier'       => (string) $r['tier'],
				'verdict'    => (string) $r['verdict'],
				'created_at' => function_exists( 'mysql2date' ) ? (string) mysql2date( 'c', (string) ( $r['created_at'] ?? '' ), false ) : '',
			),
			(array) $rows
		);
	}

	/* ─────────────────────────── Helpers ─────────────────────────────────── */

	/** After a turn: a "remember / forget that I…" request is handled ("About you"). Never throws. */
	private static function after_turn( int $user_id, string $message, int $session_id ): void {
		if ( ! class_exists( 'ZANA_User_Memory' ) || '' === ZANA_User_Memory::explicit_intent( $message ) ) {
			return;
		}
		try {
			ZANA_User_Memory::handle_turn( $user_id, $message, $session_id );
		} catch ( \Throwable $e ) {
			error_log( 'ZANA_Chat: the "About you" request could not be handled (' . get_class( $e ) . ').' );
		}
	}

	/** The turn's timings row (labels and times only). Never throws. */
	private static function timing( int $session_id, float $started, string $kind, string $status, string $how, array $more = array() ): void {
		if ( class_exists( 'ZANA_Turn_Timings' ) ) {
			ZANA_Turn_Timings::record( array( 'session_id' => $session_id, 'started' => $started, 'kind' => $kind, 'status' => $status, 'how' => $how ) + $more );
		}
	}

	private static function title_from( string $message ): string {
		$message = class_exists( 'ZANA_Attach' ) ? ZANA_Attach::unmark( $message ) : $message;
		$at = strpos( $message, 'ZDZ-DATA-START' );   // what an app's card shared with the question is no part of its name
		$t  = trim( (string) preg_replace( '/\s+/', ' ', false === $at ? $message : substr( $message, 0, $at ) ) );
		return '' !== $t ? mb_substr( $t, 0, 60 ) : __( 'Chat', 'zorderz' );
	}

	private static function fail( int $session_id, string $msg ): array {
		return array(
			'ok'         => false,
			'session_id' => (int) $session_id,
			'answer'     => $msg,
			'tier'       => 'unknown',
			'verdict'    => 'refuse',
			'error'      => $msg,
		);
	}
}
