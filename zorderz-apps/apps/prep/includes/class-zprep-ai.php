<?php
/**
 * Zorderz Prep — the one door from Prep to the Ai: customer details coded, a second road when the first gives nothing,
 * and a plain reason when neither can read.
 *
 * TWO READS, ONE LADDER
 *   read_notes()     a job's CRM notes        -> measurements
 *   read_cut_list()  a remake's pasted text   -> measurements
 *
 *   1  THE ROUTER (ZDZ_Core_LLM): the business's own key, models, prices and monthly budget. Its primary model is asked
 *      for by name, so the reader does not change from one tap to the next. When that model is busy or cannot be reached
 *      and there is still time, the router is asked once more under its own rule. It gets the time of the request less
 *      RESERVE_S, which is kept for step 2.
 *   2  THE GATEWAY (the site's model gateway, ZPREP_Gateway), by itself, in the same request, when step 1 gives nothing
 *      for any reason: not set up, too slow, refused on the shared device, an answer that cannot be read.
 *      The model Prep is set to reads first; a backup model reads with what time is left (Model Registry slot
 *      prep_backup, else the registry's fallback for the model). Its calls count in the same monthly budget, when one is
 *      set (ZDZ_LLM_Meter): once the month's money is used up neither step reads, and the screen says so.
 *   A business may use one road only (option zprep_reader 'road'). The whole ladder ends inside one deadline.
 *
 * Both roads are sent the same instructions and the same words, and their answers are read by the same code
 * (ZPREP_Parser::finish_parse()), so a job reads the same whichever road answered.
 *
 * WHAT LEAVES THE SITE
 *   First Prep's own cover (ZPREP_Reader_Cover): a line leaves only when everything on it is explained; the rest is kept
 *   here and shown to the office. Then the guard (ZPREP_Reader_Guard), so a size is not coded as a phone number. Then the
 *   site's coder on every word, on both roads: the router codes what it sends, and the gateway's words are coded here the
 *   same way. Only the codes that were sent are read back. NO CODER, OR ONE THAT FAILS: NOTHING IS SENT.
 *   Option zprep_reader 'lines' = 'coded' turns Prep's own cover off for a site whose notes are not in English (its lists
 *   are); the site's coder, the floor every app stands on, can never be turned off.
 *
 * Nothing here logs or keeps a customer's words: last() and the log lines carry code words and numbers only.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_AI {

	/** Prep's name in the router's table of callers. */
	const CALLER = 'prep';
	/** { road: both|router|gateway, lines: strict|coded, seconds: int, tell_team: bool } */
	const OPT = 'zprep_reader';
	/** The Model Registry slot of the gateway's backup model. */
	const BACKUP_SLOT = 'prep_backup';

	/** Seconds from the start of the request by which a read must be over: hosts end a request at about sixty. */
	const WALL_S = 52;
	/** Kept back from the router, so the gateway can still read. */
	const RESERVE_S = 9;
	/** With less than this the router is not asked: the gateway gets all the time left. */
	const ROUTER_MIN_S = 12;
	/** With less than this the gateway is not asked either. */
	const GATEWAY_MIN_S = 6;
	/** With less than this a slower read would not finish: the backup model reads at once, thinking little. */
	const FAST_S = 30;
	/** The most the gateway's first model may take when a second one waits behind it, and what is kept for that one. */
	const FIRST_MAX_S  = 34;
	const SECOND_NEEDS = 14;
	/** The most output a read may need (a long job's rows). */
	const MAX_OUTPUT = 12000;
	/** How many held lines the office is shown, and how much of each. */
	const SHOWN_LINES = 10;
	const SHOWN_CHARS = 300;
	/** Pictures the router takes. */
	const IMAGE_TYPES = array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' );

	/** What the Ai is told about codes, after the instructions. */
	const CODES_NOTE = "\n\nPRIVATE DETAILS ARE CODED (read this carefully):\n"
		. "- Before you read this, private details were replaced with codes: a code starts with c: or e: and stands between\n"
		. "  two special characters, Unicode U+27E6 before it and U+27E7 after it. A code stands for a customer's name, a\n"
		. "  phone number, an e-mail address or a street address. A gate, door, lockbox, alarm or keypad code is cut out: it\n"
		. "  reads \"[gate code sealed]\", \"[lockbox code sealed]\" and so on.\n"
		. "- Read everything else as usual. If a code sits where a size or a count should be, leave that size or count\n"
		. "  empty: never guess it.\n"
		. "- Where the output asks for a name, an address, a phone or an e-mail, copy the code exactly, character for\n"
		. "  character, both special characters included. If a line you quote carries a code, keep the code as it is.\n"
		. "- Never write those two characters as ordinary square brackets, and never leave them out.\n"
		. "- Never guess what a code stands for, never change one, and never write a code that was not given to you.\n"
		. "- Some other private details read \"[private 1]\", \"[private 2]\" and so on (a name, a whole address or\n"
		. "  phone field, or a whole line of the note that was kept back). Treat each exactly like a code: copy it where\n"
		. "  the output asks for that detail, and never guess what it stands for. A line that is only \"[private N]\"\n"
		. "  was kept back whole: skip it, and make no row from it.\n"
		. "- A numbered line with a size and \"[private N]\" where its name should be is still a row: read its size, its\n"
		. "  count and its color, and copy \"[private N]\" where the output asks what kind of piece it is.\n"
		. "- The text may reach you cut into several pieces, sometimes in the middle of a line or between two words.\n"
		. "  Read the pieces in order as one running text, as if nothing were cut.";

	/** @var callable|null asks the router in place of ZDZ_Core_LLM::ask() (the suites). */
	public static $router = null;
	/** @var callable|null returns the gateway client in place of a new ZPREP_Gateway (the suites). */
	public static $gateway = null;
	/** @var callable|null the clock (the suites). */
	public static $clock = null;

	/** @var array what the last read did: code words and numbers only, never a customer's words. */
	private static $last = array();
	/** @var ZPREP_Reader_Cover|null the last read's cover: what it hid, and the lines it held back. */
	private static $cover = null;

	/* ─────────────────────────────────────────────────────────────────
	 * Settings
	 * ────────────────────────────────────────────────────────────────── */

	/** The reader's settings, checked: { road, lines, seconds, tell_team }. */
	public static function clean_options( $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$s   = isset( $raw['seconds'] ) && is_numeric( $raw['seconds'] ) ? (int) $raw['seconds'] : self::WALL_S;
		return array(
			'road'      => in_array( $raw['road'] ?? '', array( 'router', 'gateway' ), true ) ? $raw['road'] : 'both',
			'lines'     => 'coded' === ( $raw['lines'] ?? '' ) ? 'coded' : 'strict',
			'seconds'   => max( 20, min( 170, $s > 0 ? $s : self::WALL_S ) ),
			'tell_team' => ! isset( $raw['tell_team'] ) || (bool) $raw['tell_team'],
		);
	}

	public static function options(): array {
		return self::clean_options( function_exists( 'get_option' ) ? get_option( self::OPT, array() ) : array() );
	}

	private static function now(): float {
		return self::$clock ? (float) call_user_func( self::$clock ) : microtime( true );
	}

	/**
	 * When a read that began with this request must be over (unix seconds). A pasted cut list has a little longer: its
	 * request does nothing else.
	 */
	public static function deadline( bool $remake = false ): float {
		$start = isset( $_SERVER['REQUEST_TIME_FLOAT'] ) && is_numeric( $_SERVER['REQUEST_TIME_FLOAT'] ) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : self::now(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- the server's own clock reading, cast to a number.
		$wall  = (float) self::options()['seconds'];
		/** Seconds a read of a job's notes, or of a remake's pasted text, may take from the start of the request. */
		$wall = (float) ( $remake ? apply_filters( 'zprep_remake_wall_seconds', $wall + 3 ) : apply_filters( 'zprep_parse_wall_seconds', $wall ) );
		return $start + max( 10.0, $wall );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * What happened
	 * ────────────────────────────────────────────────────────────────── */

	private static function blank(): array {
		return array(
			'what'     => '',
			'via'      => '',      // router | gateway | '' (nothing read it)
			'model'    => '',
			'seconds'  => 0.0,
			'router'   => '',      // why the router gave nothing, or ok, or off
			'gateway'  => '',      // the same of the gateway
			'coded'    => false,
			'guarded'  => 0,       // things opened for the reader
			'hidden'   => 0,       // numbers on a measurement line the reader could not see
			'words'    => 0,       // things it could not see
			'covered'  => 0,       // details and lines Prep covered
			'withheld' => 0,       // covered lines that may change a row
			'capped'   => false,
			'asks'     => 0,       // questions asked, on both roads
		);
	}

	/** Start a read: what it is ('notes', 'remake', ...). Nothing of an earlier one is left. */
	public static function begin( string $what ): void {
		self::$last         = self::blank();
		self::$last['what'] = $what;
		self::$cover        = null;
	}

	/** The last read in this request: code words and numbers (see blank()). */
	public static function last(): array {
		return self::$last + self::blank();
	}

	/**
	 * Is the person signed in the office: may they be shown the lines the Ai was not shown, and why? Someone who manages
	 * Prep, and never an account in Privacy View. When that cannot be asked: no.
	 */
	public static function for_office(): bool {
		try {
			$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
			return $uid > 0 && class_exists( 'ZPREP_Dashboard' ) && ZPREP_Dashboard::is_manager( $uid ) && ! self::in_privacy_view( $uid );
		} catch ( Throwable $e ) {
			return false;
		}
	}

	private static function in_privacy_view( int $uid ): bool {
		return class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid );
	}

	/**
	 * Who read it, and what the person should check:
	 *
	 *   via, model, seconds, backup, why, label   who read it (label: a sentence, for Debug)
	 *   hidden, words, withheld                   counts
	 *   check                                     what the Ai was not shown, in words: LINES OF THE NOTE, for the office
	 *   held                                      why each shown line was held, in the same order; only ever the office's
	 *
	 * A caller that sends this to a page uses for_page(), which leaves out what is the office's.
	 */
	public static function summary(): array {
		$l = self::last();
		return array(
			'via'      => (string) $l['via'],
			'model'    => (string) $l['model'],
			'seconds'  => round( (float) $l['seconds'], 1 ),
			'backup'   => self::was_backup( $l ),
			'why'      => self::was_backup( $l ) ? (string) $l['router'] : '',
			'label'    => self::label( $l ),
			'hidden'   => (int) $l['hidden'],
			'words'    => (int) $l['words'],
			'withheld' => (int) $l['withheld'],
			'held'     => self::for_office() && self::$cover ? array_map( static function ( $h ) {
				return ZPREP_Reader_Cover::reason_text( $h['why'] );
			}, array_slice( self::$cover->held(), 0, self::SHOWN_LINES ) ) : array(),
			'check'    => self::check_words( $l ),
		);
	}

	/**
	 * summary() for the page of the person signed in. Someone who is not the office gets neither the lines nor the
	 * reasons; unless the business turned it off, they are told that there is something the office should look at.
	 */
	public static function for_page(): array {
		$s = self::summary();
		if ( self::for_office() ) {
			return $s;
		}
		$missed = $s['withheld'] + $s['hidden'] + $s['words'];
		unset( $s['check'], $s['held'] );
		$s['ask_office'] = $missed > 0 && self::options()['tell_team']
			? __( 'Part of this note was not read by the Ai. Ask the office to check the rows before you cut.', 'zorderz' )
			: '';
		return $s;
	}

	private static function was_backup( array $l ): bool {
		return 'gateway' === $l['via'] && ! in_array( (string) $l['router'], array( '', 'off' ), true );
	}

	/** Who read it, as a sentence for Debug. */
	private static function label( array $l ): string {
		if ( '' === (string) $l['via'] ) {
			return '';
		}
		if ( 'router' === $l['via'] ) {
			/* translators: 1: a model's name, 2: seconds */
			$s = sprintf( __( 'Read by the Ai (%1$s) in %2$.1f s.', 'zorderz' ), (string) $l['model'], (float) $l['seconds'] );
		} elseif ( self::was_backup( $l ) ) {
			/* translators: 1: a model's name, 2: seconds, 3: why the first reader gave nothing */
			$s = sprintf( __( 'Read by the backup (%1$s) in %2$.1f s. The first reader %3$s.', 'zorderz' ), (string) $l['model'], (float) $l['seconds'], self::why_words( (string) $l['router'] ) );
		} else {
			/* translators: 1: a model's name, 2: seconds */
			$s = sprintf( __( 'Read by the gateway (%1$s) in %2$.1f s.', 'zorderz' ), (string) $l['model'], (float) $l['seconds'] );
		}
		return $s . ' ' . __( 'Customer details were coded.', 'zorderz' );
	}

	/** What the Ai was not shown, in words: never guessed around. '' when it saw everything a cutter needs. */
	private static function check_words( array $l ): string {
		$n     = (int) $l['hidden'];
		$w     = (int) $l['words'];
		$parts = array();
		if ( $n > 0 ) {
			/* translators: %d: how many numbers */
			$parts[] = sprintf( _n( '%d number on a measurement line was hidden from the Ai: it looks like a phone number, a street address or a gate code.', '%d numbers on measurement lines were hidden from the Ai: they look like a phone number, a street address or a gate code.', $n, 'zorderz' ), $n );
		}
		if ( $w > 0 ) {
			/* translators: %d: how many words */
			$parts[] = sprintf( _n( '%d word for a piece or a color was hidden from the Ai, because it is also a customer’s name.', '%d words for pieces or colors were hidden from the Ai, because they are also a customer’s name.', $w, 'zorderz' ), $w );
		}
		if ( $parts ) {
			$parts = array( implode( ' ', array_merge( $parts, array( __( 'Check the rows against the note before you cut.', 'zorderz' ) ) ) ) );
		}
		$held = self::$cover ? self::$cover->held() : array();
		$k    = count( $held );
		if ( $k > 0 ) {
			$lines = array();
			foreach ( array_slice( $held, 0, self::SHOWN_LINES ) as $h ) {
				$lines[] = mb_strlen( $h['line'], 'UTF-8' ) > self::SHOWN_CHARS
					? mb_substr( $h['line'], 0, self::SHOWN_CHARS, 'UTF-8' ) . '… ' . __( '(cut here: read this line in the note)', 'zorderz' )
					: $h['line'];
			}
			if ( $k > self::SHOWN_LINES ) {
				/* translators: %d: how many more lines */
				$lines[] = sprintf( __( 'and %d more: read the whole note.', 'zorderz' ), $k - self::SHOWN_LINES );
			}
			/* translators: %d: how many lines */
			array_unshift( $parts, sprintf( _n( 'The Ai was not shown all of %d line of this note that may change a row (to keep a name, a place or a number that is not a size private). Read it and adjust the rows:', 'The Ai was not shown all of %d lines of this note that may change a row (to keep a name, a place or a number that is not a size private). Read them and adjust the rows:', $k, 'zorderz' ), $k ) . ' ' . implode( ' ◆ ', $lines ) );
		}
		return implode( "\n", $parts );   // the last line of the note that is quoted must not run into the next sentence
	}

	/* ─────────────────────────────────────────────────────────────────
	 * The roads
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * 'ready', or why the router does not read here: 'off' (the business uses the gateway), 'no-router', 'no-model',
	 * 'no-key', 'no-workspace', 'no-prices', 'no-budget'. What is missing is set under Credentials or on the Ai usage page;
	 * until it is there the router would refuse every read, so it is not asked.
	 */
	public static function router_status(): string {
		/** False: the gateway reads, and the router is never asked. */
		if ( 'gateway' === self::options()['road'] || ! apply_filters( 'zprep_ai_router_first', true ) ) {
			return 'off';
		}
		if ( ! class_exists( 'ZDZ_Core_LLM' ) || ! method_exists( 'ZDZ_Core_LLM', 'ask' ) || ! ZPREP_Reader_Codes::coder() ) {
			return 'no-router';
		}
		$own   = self::on_own_key( 'extract' );
		$model = (string) ( $own ? ( ZDZ_Core_LLM::models()['primary'] ?? '' ) : ( ZDZ_Core_LLM::role( 'extract' )['model'] ?? '' ) );
		if ( '' === $model ) {
			return 'no-model';
		}
		if ( $own ) {
			if ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_credential' ) && '' === trim( (string) ZDZ_Core_Settings::get_credential( 'anthropic_api_key' ) ) ) {
				return 'no-key';
			}
			if ( class_exists( 'ZDZ_LLM_Anthropic' ) && method_exists( 'ZDZ_LLM_Anthropic', 'workspace' ) && '' === ZDZ_LLM_Anthropic::workspace() ) {
				return 'no-workspace';
			}
			if ( null === ZDZ_Core_LLM::prices_for( $model ) ) {
				return 'no-prices';
			}
		}
		$budget = (array) ZDZ_Core_LLM::budgets();
		return empty( $budget['set'] ) ? 'no-budget' : 'ready';
	}

	/** Does the site's own key answer this kind of call, or did the business point it at another provider (Ai usage)? */
	private static function on_own_key( string $role ): bool {
		$r = class_exists( 'ZDZ_Core_LLM' ) ? ZDZ_Core_LLM::role( $role ) : null;
		return ! is_array( $r ) || 'anthropic' === ( $r['provider'] ?? 'anthropic' );
	}

	/** Can the gateway read here: it is not switched off, its client is there, and a key and a model are set? */
	public static function gateway_ready(): bool {
		if ( 'router' === self::options()['road'] ) {
			return false;
		}
		return null !== self::$gateway || ( self::load_gateway() && ZPREP_Gateway::has_key() && '' !== ZPREP_Settings::ai_model() );
	}

	/** Can anything read here? */
	public static function ready(): bool {
		return 'ready' === self::router_status() || self::gateway_ready();
	}

	private static function load_gateway(): bool {
		if ( ! class_exists( 'ZPREP_Gateway' ) && class_exists( 'ZDZ_Core_Poe' ) ) {
			require_once __DIR__ . '/class-zprep-gateway.php';
		}
		return class_exists( 'ZPREP_Gateway' );
	}

	/** The gateway's backup model: the one set for it, else the registry's fallback for $first. '' when there is none of its own. */
	public static function backup_model( string $first ): string {
		if ( ! class_exists( 'ZDZ_Model_Registry' ) ) {
			return '';
		}
		$m = ZDZ_Model_Registry::model_for( self::BACKUP_SLOT );
		if ( '' === $m ) {
			$m = ZDZ_Model_Registry::remap( ZDZ_Model_Registry::fallback_for( $first, 'fast' ) );
		}
		return $m === $first ? '' : $m;
	}

	/** Registered on zdz_model_slots, so a connections pack or the settings page can name the model. */
	public static function register_slot( $slots ) {
		$slots = is_array( $slots ) ? $slots : array();
		if ( ! isset( $slots[ self::BACKUP_SLOT ] ) ) {
			$slots[ self::BACKUP_SLOT ] = array( 'tier' => 'fast', 'purpose' => 'reads a job\'s notes in Prep when the first reader gives nothing or time is short', 'inherit_base' => false );
		}
		return $slots;
	}

	/** Who reads here, for the settings page. */
	public static function road_label(): string {
		$st = self::router_status();
		$gw = self::gateway_ready();
		if ( 'ready' === $st ) {
			return $gw
				? __( 'The site’s Ai reads first. When it cannot answer, the model gateway reads by itself. Customer details are coded on both, and the gateway is told only words that are known to be harmless.', 'zorderz' )
				: __( 'The site’s Ai reads, with customer details coded. No model gateway stands behind it.', 'zorderz' );
		}
		$why = self::status_words( $st );
		return $gw
			? trim( __( 'The model gateway reads. It is told only words that are known to be harmless.', 'zorderz' ) . ' ' . $why )
			: trim( __( 'Nothing reads notes here yet: set up the site’s Ai or the model gateway.', 'zorderz' ) . ' ' . $why );
	}

	/** Why the router is not used, for the settings page. */
	private static function status_words( string $status ): string {
		switch ( $status ) {
			case 'off':
				return __( 'The site’s Ai is switched off for Prep.', 'zorderz' );
			case 'no-model':
				return __( 'The site’s Ai is not used: it has no model yet (Zorderz → Ai usage).', 'zorderz' );
			case 'no-key':
				return __( 'The site’s Ai is not used: its key is not set (Zorderz → Credentials).', 'zorderz' );
			case 'no-workspace':
				return __( 'The site’s Ai is not used: the workspace its key belongs to is not set (Zorderz → Credentials).', 'zorderz' );
			case 'no-prices':
				return __( 'The site’s Ai is not used: its model has no prices yet (Zorderz → Ai usage).', 'zorderz' );
			case 'no-budget':
				return __( 'The site’s Ai is not used: it has no monthly budget yet (Zorderz → Ai usage).', 'zorderz' );
			case 'no-router':
				return __( 'The site’s Ai is not available.', 'zorderz' );
		}
		return '';
	}

	/* ─────────────────────────────────────────────────────────────────
	 * The two reads
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * A job's notes -> the parsed structure, or null (failure_message() then says why).
	 *
	 * @param float $deadline unix seconds by which the whole read must be over (deadline()).
	 */
	public static function read_notes( ZPREP_Parser $parser, string $parse_input, int $lead_id, float $deadline ): ?array {
		return self::read( $parser, $parse_input, 'notes', $lead_id, $deadline );
	}

	/** A remake's pasted cut list -> the parsed structure, or null. */
	public static function read_cut_list( ZPREP_Parser $parser, string $text, float $deadline ): ?array {
		return self::read( $parser, $text, 'remake', 0, $deadline );
	}

	private static function read( ZPREP_Parser $parser, string $text, string $what, int $lead_id, float $deadline ): ?array {
		self::begin( $what );
		try {
			$out = self::through_the_roads( $parser, $text, $deadline );
		} catch ( Throwable $e ) {
			error_log( 'Prep [ai] a read stopped: ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the class of the error only; no words of the note.
			$out = null;
			if ( '' === self::$last['gateway'] ) {
				self::$last['gateway'] = 'other';
			}
		}
		self::log( $lead_id );
		return $out;
	}

	private static function through_the_roads( ZPREP_Parser $parser, string $text, float $deadline ): ?array {
		$left  = static function () use ( $deadline ): float {
			return $deadline - self::now();
		};
		$parts = self::prepared( $text );
		if ( null === $parts ) {
			self::$last['router']  = 'coder';
			self::$last['gateway'] = 'coder';   // nobody is asked: the words are never sent as written
			return null;
		}
		$read = static function ( string $answer ) use ( $parser ): ?array {
			return $parser->finish_parse( $answer );
		};

		// 1. the router
		$gateway = self::gateway_ready();
		if ( 'ready' === self::router_status() ) {
			$out = self::through_router( 'extract', $parser->system_prompt(), self::content( ZPREP_Parser::NOTE_LEAD, $parts ), $left, $read, $gateway ? self::RESERVE_S : 2 );
			if ( null !== $out ) {
				self::$last['via'] = 'router';
				return $out;
			}
		} else {
			self::$last['router'] = 'off';
		}

		// 2. the gateway, by itself
		if ( ! $gateway ) {
			self::$last['gateway'] = 'router' === self::options()['road'] ? '' : 'none';
			return null;
		}
		$coded = self::code_for_gateway( ZPREP_Reader_Codes::coder(), $parser->system_prompt(), ZPREP_Parser::NOTE_LEAD, $parts );
		if ( null === $coded ) {
			self::$last['gateway'] = 'coder';
			return null;
		}
		self::$last['coded'] = true;
		return self::through_gateway( $coded, $left, $read );
	}

	/**
	 * A person's words, covered and guarded: the parts a road may send (content(), code_for_gateway()), or null when that
	 * could not be done and nothing may go. What was held back is in summary() from then on.
	 */
	public static function prepared( string $text ): ?array {
		$coder = ZPREP_Reader_Codes::coder();
		if ( ! $coder ) {
			return null;
		}
		$text        = ZPREP_Reader_Codes::utf8( $text );
		self::$cover = new ZPREP_Reader_Cover( $coder );
		$strict      = 'strict' === self::options()['lines'];
		$covered     = $strict ? self::$cover->cover( $text ) : $text;
		if ( self::$cover->failed() ) {
			return null;
		}
		$g = ZPREP_Reader_Guard::parts( $coder, $covered, $strict );
		self::$last['guarded']  = $g['opened'];
		self::$last['hidden']   = $g['hidden'] + self::$cover->numbers();   // a short number the cover hid beside a size is said with the rest
		self::$last['words']    = $g['words'];
		self::$last['capped']   = $g['capped'];
		self::$last['covered']  = self::$cover->covered();
		self::$last['withheld'] = count( self::$cover->held() );
		return $g['parts'];
	}

	/** The router's parts for a user message: Prep's own lead, then the guarded words. */
	public static function content( string $lead, array $parts ): array {
		$out = array();
		if ( '' !== $lead ) {
			$out[] = array( 'type' => 'text', 'text' => $lead, 'company' => true );
		}
		foreach ( $parts as $p ) {
			$out[] = array( 'type' => 'text', 'text' => (string) ( $p['text'] ?? '' ) ) + ( empty( $p['company'] ) ? array() : array( 'company' => true ) );
		}
		return $out;
	}

	/**
	 * Step 1: the primary model by name; when it is busy or cannot be reached, and there is still time, the router once
	 * more under its own rule. A business that points this kind of read at another provider has that rule from the start.
	 *
	 * @param string   $role    the router's kind of call ('extract'; 'read_document' for one with pictures).
	 * @param array    $content content()'s parts, and any pictures (image_parts()).
	 * @param callable $left    the seconds left.
	 * @param callable $read    turns an answer's text into the result, or null.
	 * @param float    $reserve seconds kept for whoever reads next.
	 * @return array|null the result, or null with last()['router'] saying why.
	 */
	public static function through_router( string $role, string $system, array $content, callable $left, callable $read, float $reserve = self::RESERVE_S ): ?array {
		foreach ( self::on_own_key( $role ) ? array( true, false ) : array( false ) as $n => $primary ) {
			$span = (float) call_user_func( $left ) - $reserve;
			if ( $span < self::ROUTER_MIN_S ) {
				if ( 0 === $n ) {
					self::$last['router'] = 'notime';
				}
				return null;
			}
			$answer = self::ask_router( $role, $system, $content, $span, $primary );
			if ( null !== $answer ) {
				$out                  = call_user_func( $read, $answer );
				self::$last['router'] = null !== $out ? 'ok' : 'bad';
				return $out;
			}
			if ( ! in_array( (string) self::$last['router'], array( 'busy', 'net', 'pinned' ), true ) ) {
				return null;   // another ask would hear the same (a refused key, a spent budget, the shared device, no time)
			}
		}
		return null;
	}

	/** One question to the router: the answer's text with its codes put back for the person at the screen, or null. */
	private static function ask_router( string $role, string $system, array $content, float $span, bool $primary ): ?string {
		$t0  = self::now();
		$ctx = array(
			'caller'   => self::CALLER,
			'user_id'  => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			'deadline' => $t0 + $span,
		);
		if ( $primary ) {
			$ctx['primary_only'] = true;
		}
		self::$last['asks']++;
		$req = array(
			'system'         => $system . self::CODES_NOTE,
			'system_company' => true,   // Prep's own instructions: a piece's name in them is a piece, not a customer
			'messages'       => array( array( 'role' => 'user', 'content' => $content ) ),
			'max_output'     => self::MAX_OUTPUT,
		);
		try {
			$r = self::$router ? call_user_func( self::$router, $role, $req, $ctx ) : ZDZ_Core_LLM::ask( $role, $req, $ctx );
		} catch ( Throwable $e ) {
			error_log( 'Prep [ai] the router stopped: ' . get_class( $e ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the class of the error only.
			$r = null;
		}
		$secs                  = self::now() - $t0;
		self::$last['seconds'] = $secs;
		if ( ! is_array( $r ) ) {
			self::$last['router'] = null === $r ? 'other' : self::router_kind( $r, $secs, $span );
			return null;
		}
		self::$last['model'] = (string) ( $r['model'] ?? '' );
		self::$last['coded'] = true;
		$text                = (string) ( $r['text'] ?? '' );
		if ( 'max_tokens' === (string) ( $r['stop'] ?? '' ) || '' === trim( $text ) ) {
			self::$last['router'] = 'bad';   // cut off at the output limit: half a job is not a job
			return null;
		}
		return self::put_back( $text );
	}

	/** Why the router gave nothing, as one code word. */
	public static function router_kind( $err, float $secs, float $span ): string {
		$code = is_object( $err ) && method_exists( $err, 'get_error_code' ) ? (string) $err->get_error_code() : '';
		$d    = is_object( $err ) && method_exists( $err, 'get_error_data' ) ? $err->get_error_data() : null;
		$kind = is_array( $d ) ? (string) ( $d['kind'] ?? '' ) : '';
		$map  = array(
			'refused_kiosk'        => 'kiosk',
			'refused_month'        => 'budget',
			'refused_budget'       => 'setup',
			'refused_model'        => 'setup',
			'refused_prices'       => 'setup',
			'refused_terms'        => 'setup',
			'refused_money'        => 'cost',
			'refused_ledger'       => 'ledger',
			'refused_primary_only' => 'pinned',
			'refused_time'         => 'notime',
			'refused_coder'        => 'coder',
			'refused_picture'      => 'picture',
			'auth'                 => 'key',
			'wrong_workspace'      => 'key',
			'empty'                => 'bad',
			'bad_json'             => 'bad',
		);
		if ( isset( $map[ $kind ] ) ) {
			return $map[ $kind ];
		}
		if ( 'zdz_llm_time' === $code ) {
			return 'notime';
		}
		if ( in_array( $kind, array( 'network', 'overloaded', 'rate_limited', 'server' ), true ) ) {
			if ( $span > 0 && $secs >= 0.75 * $span ) {
				return 'slow';
			}
			return 'network' === $kind ? 'net' : 'busy';
		}
		return 'other';
	}

	/**
	 * Step 2: the gateway. With time in hand the model Prep is set to, then the backup model with what is left; with
	 * little time the backup model at once, thinking little.
	 */
	private static function through_gateway( array $coded, callable $left, callable $read ): ?array {
		$remain = (int) floor( call_user_func( $left ) - 2 );
		if ( $remain < self::GATEWAY_MIN_S ) {
			self::$last['gateway'] = 'notime';
			return null;
		}
		$first  = ZPREP_Settings::ai_model();
		$second = self::backup_model( $first );
		/** How hard the backup model thinks: it reads when time is short. */
		$little = array( 'thinking_level' => (string) apply_filters( 'zprep_parse_fallback_thinking_level', 'low' ) );
		if ( $remain < self::FAST_S ) {
			return self::ask_gateway( $coded, '' !== $second ? $second : $first, $little, $remain, $read );
		}
		/** How hard the model Prep is set to thinks, in any family's words: each family is sent only its own. */
		$usual = (array) apply_filters( 'zprep_parse_knobs', array( 'output_effort' => 'max', 'thinking_budget' => 8192 ) );
		$cap   = '' === $second ? $remain : (int) max( 8, min( self::FIRST_MAX_S, floor( $remain + 2 - self::SECOND_NEEDS ) ) );
		$out   = self::ask_gateway( $coded, $first, $usual, $cap, $read );
		if ( null !== $out || '' === $second || in_array( (string) self::$last['gateway'], array( 'key', 'points', 'none', 'budget', 'ledger' ), true ) ) {
			return $out;   // read; or nobody else to ask; or another model would hear the same
		}
		$remain = (int) floor( call_user_func( $left ) - 2 );
		return $remain >= 8 ? self::ask_gateway( $coded, $second, $little, $remain, $read ) : null;
	}

	/** One question to the gateway. The result, or null with last()['gateway'] saying why. */
	private static function ask_gateway( array $coded, string $model, array $knobs, int $seconds, callable $read ): ?array {
		self::$last['asks']++;
		self::load_gateway();
		$client = self::$gateway ? call_user_func( self::$gateway ) : new ZPREP_Gateway( '', $model );
		$r      = $client->ask(
			array( array( 'role' => 'system', 'content' => $coded['system'] ), array( 'role' => 'user', 'content' => $coded['user'] ) ),
			$knobs + array( '_role' => 'extract', '_coded' => ( class_exists( 'ZDZ_Core_LLM' ) ? ZDZ_Core_LLM::count_codes( $coded['system'] . $coded['user'] ) : 0 ) + (int) self::$last['covered'] ),
			$model,
			(float) $seconds
		);
		self::$last['seconds'] = (float) ( $r['seconds'] ?? 0 );
		self::$last['model']   = (string) ( $r['model'] ?? $model );
		$out                   = is_string( $r['text'] ?? null ) ? call_user_func( $read, call_user_func( $coded['decode'], $r['text'] ) ) : null;
		if ( null === $out ) {
			$kind                  = (string) ( $r['kind'] ?? 'other' );
			self::$last['gateway'] = 'ok' === $kind ? 'bad' : $kind;
			self::$last['model']   = '';
			return null;
		}
		self::$last['gateway'] = 'ok';
		self::$last['via']     = 'gateway';
		return $out;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * Coding for the gateway, and reading an answer back
	 * ────────────────────────────────────────────────────────────────── */

	/**
	 * The two texts of a read with customer details coded as the router codes them, and the way back:
	 * { system, user, decode }. null: the coder failed, and nothing may be sent.
	 *
	 * @param string $system the instructions (Prep's own words: company text).
	 * @param string $lead   Prep's own words that open the user message.
	 * @param array  $parts  the guard's parts.
	 */
	public static function code_for_gateway( $coder, string $system, string $lead, array $parts ): ?array {
		if ( ! is_object( $coder ) ) {
			return null;
		}
		try {
			if ( method_exists( $coder, 'new_request' ) ) {
				$coder->new_request();   // one code per detail within this read, other codes in the next
			}
			$company = array( 'company' => true );
			$sys     = ZPREP_Reader_Codes::code( $coder, $system . self::CODES_NOTE, $company );
			$usr     = ZPREP_Reader_Codes::code( $coder, $lead, $company );
			// The gateway passes questions on, so a word nobody checked is held here as well. With Prep's own cover on, every line
			// was explained word by word already; without it (notes in another language) this is the only thing that looks at them.
			$held = new ZDZ_LLM_Stand_Ins();
			$open = 'coded' === self::options()['lines'];
			foreach ( $parts as $p ) {
				$t = ZPREP_Reader_Codes::code( $coder, (string) ( $p['text'] ?? '' ), empty( $p['company'] ) ? array() : $company );
				if ( $open && empty( $p['company'] ) ) {
					$t    = null === $held ? null : $held->hide( $t );
					$held = null === $t ? null : $held;
				}
				$usr .= (string) $t;
			}
			$allowed_c = array_merge( ZDZ_Private::codes( $sys ), ZDZ_Private::codes( $usr ) );
			$allowed_e = array_merge( ZDZ_Private::sealed_codes( $sys ), ZDZ_Private::sealed_codes( $usr ) );
			if ( null === $held ) {
				return null;
			}
			$sys .= $held->count() ? ZDZ_LLM_Stand_Ins::NOTE : '';
			return array(
				'system' => $sys,
				'user'   => $usr,
				'decode' => static function ( $text ) use ( $coder, $allowed_c, $allowed_e, $held ): string {
					// only the codes that were sent are read back; anything else the model wrote as a code is dropped
					return self::put_back( (string) $held->show( (string) $coder->from_reader( (string) $text, $allowed_c, null, $allowed_e ), true ) );
				},
			);
		} catch ( Throwable $e ) {
			error_log( 'Prep [ai] the coder stopped: ' . get_class( $e ) . '. Nothing was sent.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the class of the error only.
			return null;
		}
	}

	/**
	 * Codes and covers -> the words they stand for, for the person reading the job. Who that is was decided before any
	 * read: every handler checks access first, and Prep already shows that person the note itself. An account in Privacy
	 * View gets neither. Every code sits inside a JSON string, so each is put back JSON-escaped.
	 */
	private static function put_back( string $text ): string {
		$coder = ZPREP_Reader_Codes::coder();
		$show  = ! self::in_privacy_view( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		if ( $coder && false !== strpos( $text, '⟦' ) ) {
			$text = (string) preg_replace_callback(
				'/⟦[ce]:[A-Za-z0-9_\-]*⟧/u',
				static function ( $m ) use ( $coder, $show ) {
					$plain = (string) $coder->decode( $m[0], $show );
					$j     = json_encode( $plain, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
					return is_string( $j ) && strlen( $j ) >= 2 ? substr( $j, 1, -1 ) : $plain;
				},
				$text
			);
		}
		return $show && self::$cover ? self::$cover->uncover( $text ) : $text;
	}

	/**
	 * Pictures given as data: addresses -> the router's picture parts, or null when any of them is one it does not take.
	 *
	 * @param string[] $images
	 */
	public static function image_parts( array $images ): ?array {
		$out = array();
		foreach ( $images as $u ) {
			$comma = is_string( $u ) ? strpos( $u, ',' ) : false;
			if ( false === $comma || $comma > 80 || 0 !== strpos( $u, 'data:' ) ) {
				return null;
			}
			$head = strtolower( substr( $u, 5, $comma - 5 ) );   // "image/jpeg;base64"
			$type = ';base64' === substr( $head, -7 ) ? substr( $head, 0, -7 ) : '';
			$type = 'image/jpg' === $type ? 'image/jpeg' : $type;
			$data = substr( $u, $comma + 1 );
			if ( ! in_array( $type, self::IMAGE_TYPES, true ) || '' === $data ) {
				return null;
			}
			$out[] = array( 'type' => 'image', 'media_type' => $type, 'data' => $data );
		}
		return $out ? $out : null;
	}

	/* ─────────────────────────────────────────────────────────────────
	 * Said plainly
	 * ────────────────────────────────────────────────────────────────── */

	/** Why a road gave nothing: the end of a sentence that begins with who it was. */
	public static function why_words( string $kind ): string {
		switch ( $kind ) {
			case 'kiosk':
				return __( 'is not available on the shared device', 'zorderz' );
			case 'budget':
				return __( 'has used up its budget for this month', 'zorderz' );
			case 'setup':
			case 'none':
				return __( 'is not set up', 'zorderz' );
			case 'cost':
				return __( 'could not take a read this large', 'zorderz' );
			case 'ledger':
				return __( 'could not check its budget', 'zorderz' );
			case 'notime':
				return __( 'did not have enough time', 'zorderz' );
			case 'slow':
				return __( 'took too long', 'zorderz' );
			case 'busy':
				return __( 'is busy right now', 'zorderz' );
			case 'net':
				return __( 'could not be reached', 'zorderz' );
			case 'key':
				return __( 'refused the site’s key', 'zorderz' );
			case 'points':
				return __( 'has nothing left on its account', 'zorderz' );
			case 'bad':
				return __( 'gave an answer that could not be used', 'zorderz' );
			case 'picture':
				return __( 'does not take this kind of picture', 'zorderz' );
			case 'coder':
				return __( 'was not asked, because the customer details could not be coded', 'zorderz' );
		}
		return __( 'could not answer', 'zorderz' );
	}

	/** What an administrator can do about the last failure (or about $kinds, its code words), or '' when it is nobody's to fix. */
	public static function admin_words( ?array $kinds = null ): string {
		$l    = self::last();
		$both = null !== $kinds ? $kinds : array( (string) $l['router'], (string) $l['gateway'] );
		if ( array_intersect( $both, array( 'key', 'none', 'points' ) ) ) {
			return __( 'An administrator can check Zorderz → Credentials.', 'zorderz' );
		}
		if ( array_intersect( $both, array( 'budget', 'ledger', 'setup' ) ) ) {
			return __( 'An administrator can check Zorderz → Ai usage.', 'zorderz' );
		}
		return '';
	}

	/**
	 * Why the last read gave nothing, for the person at the screen: the real reason, never one line for every failure and
	 * never the service's own words.
	 *
	 * @param string $what  what was read, as it stands in the sentence ("the notes", "the cut list").
	 * @param string $retry what the person can do next on that screen.
	 */
	public static function failure_message( string $what = '', string $retry = '' ): string {
		$what  = '' !== $what ? $what : __( 'the notes', 'zorderz' );
		$retry = '' !== $retry ? $retry : __( 'Tap Reload to try again.', 'zorderz' );
		$l     = self::last();
		$r     = in_array( (string) $l['router'], array( '', 'off' ), true ) ? '' : (string) $l['router'];
		$g     = (string) $l['gateway'];
		$late  = array( 'slow', 'notime', '' );
		if ( '' !== $r . $g && in_array( $r, $late, true ) && in_array( $g, $late, true ) ) {
			/* translators: %s: what was read ("the notes") */
			$msg = sprintf( __( 'The Ai could not read %s in time.', 'zorderz' ), $what );
		} elseif ( 'coder' === $g || ( 'coder' === $r && '' === $g ) ) {
			/* translators: %s: what was read ("the notes") */
			$msg = sprintf( __( 'The Ai could not read %s: it was not asked, because the customer details could not be coded.', 'zorderz' ), $what );
		} elseif ( $r === $g && in_array( $r, array( 'budget', 'ledger' ), true ) ) {
			/* translators: 1: what was read ("the notes"), 2: why nothing read it ("has used up its budget for this month") */
			$msg = sprintf( __( 'The Ai could not read %1$s: it %2$s.', 'zorderz' ), $what, self::why_words( $r ) );   // both readers share one budget
		} elseif ( '' !== $r && '' !== $g ) {
			/* translators: 1: what was read ("the notes"), 2: why the first reader gave nothing ("is busy right now"), 3: why the backup did not */
			$msg = sprintf( __( 'The Ai could not read %1$s. The first reader %2$s, and the backup %3$s.', 'zorderz' ), $what, self::why_words( $r ), self::why_words( $g ) );
		} else {
			/* translators: 1: what was read ("the notes"), 2: why nothing read it ("is busy right now") */
			$msg = sprintf( __( 'The Ai could not read %1$s: it %2$s.', 'zorderz' ), $what, self::why_words( '' !== $r ? $r : $g ) );
		}
		return implode( ' ', array_filter( array( $msg, self::admin_words(), $retry ) ) );
	}

	/** What the page calls things (assets/js/reader-notes.js, as zprepWidgetData.reader). */
	public static function page_words(): array {
		return array(
			'office'  => __( 'For the office', 'zorderz' ),
			/* translators: %d: how many warnings */
			'to_read' => __( '%d to read', 'zorderz' ),
			'nothing' => __( 'Nothing to read', 'zorderz' ),
			/* translators: %d: how many notes are inside */
			'details' => __( 'Details (%d)', 'zorderz' ),
			'hide'    => __( 'Hide details', 'zorderz' ),
			'why'     => __( 'Why (Debug mode):', 'zorderz' ),
			/* translators: %d: an HTTP status */
			'late'    => __( 'The server took too long to answer (HTTP %d). Try again.', 'zorderz' ),
			/* translators: %d: an HTTP status */
			'odd'     => __( 'The server sent an answer Prep cannot read (HTTP %d). Try again.', 'zorderz' ),
		);
	}

	/** One line per read: who was asked, what each said, how long. Code words and numbers only. */
	private static function log( int $lead_id ): void {
		$l = self::last();
		error_log( sprintf( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- one line per read, code words and numbers only.
			'Prep [ai] %s%s: router=%s gateway=%s via=%s model=%s %.1fs coded=%s guarded=%d hidden=%d words=%d asks=%d covered=%d shown=%d',
			$l['what'],
			$lead_id > 0 ? ' lead #' . $lead_id : '',
			'' !== (string) $l['router'] ? (string) $l['router'] : '-',
			'' !== (string) $l['gateway'] ? (string) $l['gateway'] : '-',
			'' !== (string) $l['via'] ? (string) $l['via'] : 'none',
			'' !== (string) $l['model'] ? (string) preg_replace( '/[^A-Za-z0-9_.:\-\/]/', '', (string) $l['model'] ) : '-',
			(float) $l['seconds'],
			! empty( $l['coded'] ) ? 'yes' : 'no',
			(int) $l['guarded'],
			(int) $l['hidden'],
			(int) $l['words'],
			(int) $l['asks'],
			(int) $l['covered'],
			(int) $l['withheld']
		) );
	}

	/* ─────────────────────────────────────────────────────────────────
	 * The settings page's test
	 * ────────────────────────────────────────────────────────────────── */

	/** A small real question on each road that is set up, asked as a read asks it: { ok, message }. */
	public static function test(): array {
		$said = array();
		$ok   = false;
		$st   = self::router_status();
		if ( 'ready' === $st ) {
			self::begin( 'test' );
			$answer = self::ask_router( 'extract', 'You are a connectivity probe. Reply with the single word: PONG', array( array( 'type' => 'text', 'text' => 'ping' ) ), 40.0, self::on_own_key( 'extract' ) );
			$ok     = null !== $answer;
			$said[] = $ok
				/* translators: 1: a model's name, 2: seconds */
				? sprintf( __( 'The site’s Ai (%1$s) answered in %2$.1f s.', 'zorderz' ), (string) self::$last['model'], (float) self::$last['seconds'] )
				/* translators: %s: why ("is busy right now") */
				: sprintf( __( 'The site’s Ai %s.', 'zorderz' ), self::why_words( (string) self::$last['router'] ) );
		} else {
			$said[] = self::status_words( $st );
		}
		if ( self::gateway_ready() ) {
			self::begin( 'test' );
			$model  = ZPREP_Settings::ai_model();
			$answer = self::ask_gateway( array(
				'system' => 'You are a connectivity probe. Reply with the single word: PONG',
				'user'   => 'ping',
				'decode' => static function ( $t ) { return (string) $t; },
			), $model, array( 'thinking_level' => 'low' ), 40, static function ( string $t ): ?array {
				return '' !== trim( $t ) ? array( $t ) : null;
			} );
			$ok     = $ok || null !== $answer;
			$said[] = null !== $answer
				/* translators: 1: a model's name, 2: seconds */
				? sprintf( __( 'The model gateway (%1$s) answered in %2$.1f s.', 'zorderz' ), (string) self::$last['model'], (float) self::$last['seconds'] )
				/* translators: %s: why ("refused the site’s key") */
				: sprintf( __( 'The model gateway %s.', 'zorderz' ), self::why_words( (string) self::$last['gateway'] ) );
		} elseif ( 'router' !== self::options()['road'] ) {
			$said[] = __( 'The model gateway is not set up.', 'zorderz' );
		}
		return array( 'ok' => $ok, 'message' => implode( ' ', array_filter( $said ) ) );
	}
}
