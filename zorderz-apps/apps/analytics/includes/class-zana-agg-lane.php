<?php
/**
 * ZANA_Agg_Lane — the chat of an account in Privacy View whose chat is totals only (its level is "Aggregate figures" and
 * the chat's switch is on: ZDZ_Privacy_View::chat_aggregate()).
 *
 * ONE SOURCE. Such a chat is answered by Charts' own door for that level and by nothing else: no model, no billing
 * system, CRM, mail, messages, documents, web or research, no history, no memory, no attachment. Each message is a new
 * question. Charts' door answers with totals over groups of a few customers or more, or refuses; whatever it does not
 * answer is "Not available at this access level". Nothing falls back to another source.
 *
 *   the account sends a message (admin-ajax zana_send_message)
 *     └─ ZANA_Ajax::ajax_send_message(), after its nonce and app check: send()
 *          └─ ZCH_Agg::ask( $uid, $message, 'chat' ), in THIS request (the door checks the signed-in session's passkey,
 *             so a background job could never be answered)
 *          └─ render(): fixed text made from the door's own fields: title, what was counted, the figure or a small table,
 *             the same group's other figures, the notes, "Data through …"
 *          └─ the question and the answer are kept in the account's own chat, the answer's figures beside them
 *
 * THE FLOOR. floor() is asked at every other way into the chat's sources (the turn, the model client, background turns,
 * research, records, charts, apps' answers, web pages, the ledger's readers, replies in Messages), and three nets stand
 * behind them for this account: the app's verbs, its REST routes and its other admin-ajax actions all answer with the
 * one refusal, also those another part of the app adds later.
 *
 * FIGURES THAT STAY READABLE. The kernel masks everything the account is sent, numbers that match a document included.
 * It asks chat_figures() which figures and labels each of this reply's own answers holds, and keeps those, in exactly
 * those texts. They are kept per chat with the hash of the answer's text, and are given only for the signed-in account's
 * own answers, only for the request being answered, only while the level and the switch are on.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Agg_Lane {

	/** The one refusal: the sentence Charts, its hub and its page use for this level. */
	const REFUSAL = 'Not available at this access level';

	/** How the sentence for a hub that does not answer begins (ZCH_Hub_Client::unavailable()). */
	const HUB_AWAY = 'Charts hub unavailable';

	/** The door's other fixed sentences; any other words from it are never passed on. */
	const BUSY    = 'Too many requests. Wait a minute and try again.';
	const FAILED  = 'Charts could not answer that. Try again.';
	const TOO_BIG = 'That is too many groups to show at once. Ask for a shorter period or fewer groups.';

	/** The smallest group that ever has a figure, whatever a reply says. */
	const LEAST = 5;

	/** The chat's replies to this account that can carry its answers (the kernel reads this list). */
	const REPLY_ACTIONS = array( 'zana_send_message', 'zana_load_session' );

	/**
	 * The app's other admin-ajax actions the account could reach: refused before their own handler runs. Kept open: the
	 * two replies above, the list of its own chats and the nonce refresh.
	 */
	const CLOSED_AJAX = array( 'zana_list_memories', 'zana_cancel_pending_action', 'zana_confirm_zim_dm' );

	/** An answer's figures, by chat: option zana_agg_figs_<chat id> = message id => { u, h, n, l }. The oldest go first. */
	const FIGS_OPT  = 'zana_agg_figs_';
	const FIGS_KEEP = 300;

	/** The kernel's own limits for one answer: more, or longer, and it takes none of them. */
	const MAX_NUMBERS     = 5000;
	const MAX_LABELS      = 1000;
	const MAX_LABEL_BYTES = 1000;

	/**
	 * A separator row's dashes. The kernel codes a number that has a word for a document ("job", "invoice", "no.") within
	 * about twelve characters of it, and the measure "Jobs" is such a word. So a figure always has a table cell to
	 * itself, the measure stands only in the header, and this row keeps the two apart.
	 */
	const SEP = '------------';

	/** The classes asked. Private: only a test sets them, through Reflection. */
	private static $kernel = 'ZDZ_Privacy_View';
	private static $door   = 'ZCH_Agg';
	private static $hub    = 'ZCH_Hub_Client';

	/** The answers THIS reply carries: action => list of { text, numbers, labels }, for one account. Written only by carry(). */
	private static $carried     = array();
	private static $carried_uid = 0;

	public static function boot(): void {
		foreach ( self::CLOSED_AJAX as $a ) {
			add_action( 'wp_ajax_' . $a, array( __CLASS__, 'refuse_ajax' ), 0 );
		}
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'refuse_rest' ), 0, 3 );
		add_filter( 'zdz_register_capabilities', array( __CLASS__, 'guard_verbs' ), 2000 );   // after every part of the app has added its own
		add_action( 'deleted_user', array( __CLASS__, 'forget_account' ), 10, 1 );
		add_filter( 'zana_chat_features', array( __CLASS__, 'features' ), 100, 2 );
		add_filter( 'zana_chat_starters', array( __CLASS__, 'starters' ), 100, 2 );
	}

	/* ─────────────────────────── who ─────────────────────────── */

	/**
	 * Is this account's chat totals only? The kernel says (chat_aggregate()). A kernel without that method: Privacy View
	 * on and the level set. One that fails: yes for an account in Privacy View (the narrow way), else no.
	 */
	public static function active( $uid ): bool {
		$uid = (int) $uid;
		$k   = self::$kernel;
		if ( $uid <= 0 || ! class_exists( $k ) ) {
			return false;
		}
		try {
			if ( method_exists( $k, 'chat_aggregate' ) ) {
				return true === $k::chat_aggregate( $uid );
			}
			return method_exists( $k, 'is_on' ) && method_exists( $k, 'level' ) && true === (bool) $k::is_on( $uid ) && 'aggregate' === $k::level( $uid );
		} catch ( \Throwable $e ) {
			try {
				return method_exists( $k, 'is_on' ) && true === (bool) $k::is_on( $uid );
			} catch ( \Throwable $e2 ) {
				return false;
			}
		}
	}

	/** Must a source refuse? For the account named, and for the one signed in, whichever of them is totals only. */
	public static function floor( $uid = null ): bool {
		$me = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		return self::active( $me ) || ( null !== $uid && (int) $uid !== $me && self::active( (int) $uid ) );
	}

	/** The refusal as a verb answers it. */
	public static function refused( string $verb = '' ): array {
		return array( 'success' => false, 'answered' => false, 'denied' => true, 'reason' => 'access_level', 'message' => self::REFUSAL, 'verb' => $verb );
	}

	/* ─────────────────────────── the nets ─────────────────────────── */

	/** admin-ajax, before the action's own handler. */
	public static function refuse_ajax(): void {
		if ( self::floor() ) {
			wp_send_json_error( array( 'message' => self::REFUSAL ), 403 );
		}
	}

	/** Every REST route of this app, before its permission check and its handler. */
	public static function refuse_rest( $response, $handler = null, $request = null ) {
		$route = is_object( $request ) && method_exists( $request, 'get_route' ) ? (string) $request->get_route() : '';
		if ( 0 !== stripos( $route, '/' . ZDZ_REST_NS . '/analytics' ) || ! self::floor() ) {
			return $response;
		}
		return new WP_Error( 'zana_access_level', self::REFUSAL, array( 'status' => 403 ) );
	}

	/** Every verb of this app, whichever part of it registered it: the floor is asked when the verb is. */
	public static function guard_verbs( $caps ) {
		foreach ( is_array( $caps ) ? $caps : array() as $verb => $row ) {
			if ( ! is_array( $row ) || ZANA_APP_ID !== ( $row['descriptor']['app'] ?? ( $row['app'] ?? '' ) ) ) {
				continue;
			}
			foreach ( array( 'callable', 'callback' ) as $k ) {
				if ( ! empty( $row[ $k ] ) && is_callable( $row[ $k ] ) ) {
					$cb                  = $row[ $k ];
					$caps[ $verb ][ $k ] = function ( $args = array() ) use ( $cb, $verb ) {
						$uid = is_array( $args ) ? (int) ( $args['user_id'] ?? ( $args['requesting_user_id'] ?? 0 ) ) : 0;
						return ZANA_Agg_Lane::floor( $uid ) ? ZANA_Agg_Lane::refused( (string) $verb ) : call_user_func( $cb, $args );
					};
				}
			}
		}
		return $caps;
	}

	/* ─────────────────────────── its page ─────────────────────────── */

	/** The page offers this account none of the chat's extras (memory, documents, drafts): each would only be refused. */
	public static function features( $on, $uid = 0 ) {
		return self::active( $uid ) ? array_fill_keys( array_keys( (array) $on ), false ) : $on;
	}

	/** Questions such a chat can answer, in place of its role's list, which asks for records it never gives. */
	public static function starters( $list, $uid = 0 ) {
		return ! self::active( $uid ) ? $list : array(
			__( 'How many jobs did we do last year?', 'zorderz' ),
			__( 'Jobs by month this year', 'zorderz' ),
			__( 'Jobs by town last year', 'zorderz' ),
			__( 'Distinct customers by year', 'zorderz' ),
		);
	}

	/** What the page says of such a chat, in place of the note every account in Privacy View gets (none for anyone else). */
	public static function words( $uid = 0 ): array {
		return ! self::active( $uid ) ? array() : array(
			'pvNote' => __( 'This chat answers with totals only: figures over groups of customers. It shows no names, lists or documents.', 'zorderz' ),
		);
	}

	/* ─────────────────────────── the send ─────────────────────────── */

	/**
	 * One message of the account's, answered and kept in its own chat. The chat's own result: { ok, session_id,
	 * message_id, answer, tier, verdict, route }, or { ok: false, error, … } with nothing kept.
	 */
	public static function send( int $uid, int $session_id, string $message, bool $files = false ): array {
		$started = microtime( true );
		$message = trim( wp_strip_all_tags( $message ) );
		$message = class_exists( 'ZANA_Sealed' ) ? (string) ZANA_Sealed::cut( $message ) : $message;
		$fail    = function ( string $why ) { return array( 'ok' => false, 'session_id' => 0, 'answer' => $why, 'tier' => 'unknown', 'verdict' => 'refuse', 'error' => $why ); };
		if ( '' === $message && ! $files ) {
			return $fail( __( 'Empty message.', 'zorderz' ) );
		}
		if ( $session_id > 0 && class_exists( 'ZANA_PV_DM_Agent' ) && ZANA_PV_DM_Agent::closed_to( $session_id ) ) {
			return $fail( __( 'These are notes for a Messages thread; ask in a chat.', 'zorderz' ) );
		}
		$q    = ZANA_Chat::keep( $uid, $session_id, 'user', '' !== $message ? $message : __( '(a file was attached)', 'zorderz' ) );
		$a    = $files ? self::plain( self::REFUSAL, 'refused' ) : self::render( ...self::ask_door( $uid, $message ) );
		$done = in_array( $a['status'], array( 'ok', 'small' ), true );
		$m    = ZANA_Chat::keep( $uid, $q['session_id'], 'assistant', $a['text'], $done ? 'confirmed' : 'unknown', $done ? 'ok' : 'refuse' );
		self::remember( $m['session_id'], $m['id'], $uid, $a['text'], $a['numbers'], $a['labels'] );
		self::carry( $uid, 'zana_send_message', $a['text'], $a['numbers'], $a['labels'] );
		if ( class_exists( 'ZANA_Turn_Timings' ) ) {
			ZANA_Turn_Timings::record( array( 'session_id' => $m['session_id'], 'started' => $started, 'kind' => 'totals only', 'status' => $done ? 'ok' : ( in_array( $a['status'], array( 'unavailable', 'error' ), true ) ? 'failed' : 'refused' ), 'how' => 'charts' ) );
		}
		return array( 'ok' => true, 'session_id' => $m['session_id'], 'message_id' => $m['id'], 'answer' => $a['text'], 'tier' => $done ? 'confirmed' : 'unknown', 'verdict' => $done ? 'ok' : 'refuse', 'route' => 'aggregate' );
	}

	/** Ask Charts' door: array( http status, body ). No door, a door that fails or answers in another shape: refused. */
	private static function ask_door( int $uid, string $question ): array {
		$no = array( 403, array( 'code' => 'no_door', 'message' => self::REFUSAL ) );
		if ( ! class_exists( self::$door ) || ! method_exists( self::$door, 'ask' ) ) {
			return $no;
		}
		try {
			$r = call_user_func( array( self::$door, 'ask' ), $uid, $question, 'chat' );
		} catch ( \Throwable $e ) {
			error_log( 'ZANA_Agg_Lane: Charts\' door failed (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only
			return $no;
		}
		return is_array( $r ) && array( 0, 1 ) === array_keys( $r ) ? array( (int) $r[0], $r[1] ) : $no;
	}

	/* ─────────────────────────── the text ─────────────────────────── */

	private static function plain( string $text, string $status ): array {
		return array( 'text' => $text, 'numbers' => array(), 'labels' => array(), 'status' => $status );
	}

	/** Charts' own sentence for a hub that does not answer. */
	private static function hub_away( string $said ): string {
		try {
			$u = class_exists( self::$hub ) && method_exists( self::$hub, 'unavailable' ) ? call_user_func( array( self::$hub, 'unavailable' ) ) : null;
			$m = is_array( $u ) ? ( $u['error']['message'] ?? '' ) : '';
			if ( is_string( $m ) && 0 === strpos( $m, self::HUB_AWAY ) ) {
				return $m;
			}
		} catch ( \Throwable $e ) {
			unset( $e );
		}
		return 0 === strpos( $said, self::HUB_AWAY ) && strlen( $said ) <= 200 && false === strpbrk( $said, "<>\n\r" ) ? $said : self::HUB_AWAY . '.';
	}

	/**
	 * The door's reply as the chat's text { text, numbers, labels, status }, made from its own fields and nothing else.
	 * Anything that is not a figure, "fewer than N" or one of the door's fixed sentences is the refusal.
	 */
	public static function render( int $http, $body ): array {
		$no     = self::plain( self::REFUSAL, 'refused' );
		$status = is_array( $body ) && is_string( $body['status'] ?? null ) ? $body['status'] : '';
		$said   = is_array( $body ) && is_string( $body['message'] ?? null ) ? $body['message'] : '';
		if ( 'ok' !== $status && 'small' !== $status ) {
			if ( '' === $status && is_array( $body ) && 'rate' === ( $body['code'] ?? '' ) && self::BUSY === $said ) {
				return self::plain( self::BUSY, 'rate' );
			}
			if ( 'unavailable' === $status ) {
				return self::plain( self::hub_away( $said ), 'unavailable' );
			}
			if ( 'too_big' === $status ) {
				return self::plain( self::TOO_BIG, 'too_big' );
			}
			return 'error' === $status && self::FAILED === $said ? self::plain( self::FAILED, 'error' ) : $no;
		}
		if ( 'small' === $status ) {
			return self::small( $body );
		}
		if ( 200 !== $http || ! is_array( $body['measure'] ?? null ) || ! is_string( $body['measure']['key'] ?? null ) ) {
			return $no;
		}
		$rows = array();
		foreach ( is_array( $body['rows'] ?? null ) ? $body['rows'] : array() as $r ) {
			$r = is_array( $r ) ? array_values( $r ) : array();
			if ( 4 === count( $r ) && false === $r[3] && ( is_int( $r[2] ) || is_float( $r[2] ) ) && is_finite( (float) $r[2] ) && is_string( $r[0] ) && is_string( $r[1] ) ) {
				$rows[] = $r;
			}
		}
		return $rows ? self::figures( $body, $rows ) : self::small( $body );   // "ok" with nothing that may be shown reads as "fewer than N"
	}

	private static function least( array $body ): int {
		return max( self::LEAST, is_int( $body['min_customers'] ?? null ) ? $body['min_customers'] : self::LEAST );
	}

	private static function small( array $body ): array {
		$min            = self::least( $body );
		$out            = self::head( $body );
		/* translators: %d: how many customers a group needs */
		$out['lines'][] = '**' . sprintf( __( 'fewer than %d', 'zorderz' ), $min ) . '**';
		/* translators: %d: how many customers a group needs */
		$out['lines'][] = sprintf( __( 'No group of %d or more customers here, so there is no figure to show.', 'zorderz' ), $min );
		return self::done( $out, $body, 'small' );
	}

	/** One table: header cells, and rows of cells already written; the last cell of each row is a figure. */
	private static function table( array $head, array $rows, array $right ): string {
		$sep = array_map( function ( $r ) { return self::SEP . ( $r ? ':' : '' ); }, $right );
		return '| ' . implode( ' | ', $head ) . " |\n|" . implode( '|', $sep ) . "|\n" . implode( "\n", array_map( function ( $c ) { return '| ' . implode( ' | ', $c ) . ' |'; }, $rows ) );
	}

	/**
	 * The figures of an answer. Each stands with the period it is of when the question asked by time, and with its group
	 * when it was split, also when only one of them is left to show: a lone figure never reads as the whole.
	 */
	private static function figures( array $body, array $rows ): array {
		$key     = $body['measure']['key'];
		$measure = self::label( $body['measure']['label'] ?? '' );
		$measure = '' !== $measure ? $measure : __( 'Figure', 'zorderz' );
		$by      = is_array( $body['split'] ?? null ) && 'none' !== ( $body['split']['key'] ?? '' ) ? self::label( $body['split']['label'] ?? '' ) : '';
		$timed   = is_array( $body['grain'] ?? null ) && 'none' !== ( $body['grain']['key'] ?? 'none' );
		$groups  = array_unique( array_column( $rows, 1 ) );
		$total   = is_array( $body['total'] ?? null ) ? $body['total'] : array();
		$one     = 1 === count( $rows );
		$out     = self::head( $body );
		$cols    = array();   // the cell of a row => its heading
		if ( $timed || count( array_unique( array_column( $rows, 0 ) ) ) > 1 ) {
			$cols[0] = __( 'Period', 'zorderz' );
		}
		if ( count( $groups ) > 1 || ! in_array( $groups[0], array( '', 'All jobs' ), true ) ) {
			$cols[1] = '' !== $by ? $by : __( 'Group', 'zorderz' );
		}

		$out['labels'][] = $measure;
		$out['labels'][] = $by;
		$table           = array();
		foreach ( $rows as $r ) {
			$line = array();
			foreach ( array_keys( $cols ) as $c ) {
				$line[] = $out['labels'][] = self::label( $r[ $c ] );
			}
			$fig              = self::fig( $r[2], $key );
			$out['numbers'][] = $fig;
			$line[]           = $one ? '**' . $fig . '**' : $fig;
			$table[]          = $line;
		}
		$out['lines'][] = self::table( array_merge( array_values( $cols ), array( $measure ) ), $table, array_merge( array_fill( 0, count( $cols ), false ), array( true ) ) );

		if ( $one ) {
			$also = array();
			foreach ( array( 'jobs' => __( 'Jobs', 'zorderz' ), 'customers' => __( 'Distinct customers', 'zorderz' ), 'revenue' => __( 'Revenue', 'zorderz' ) ) as $k => $words ) {
				$v = $total[ $k ] ?? null;
				if ( $k !== $key && ( is_int( $v ) || ( 'revenue' === $k && is_float( $v ) ) ) ) {
					$also[ $words ] = self::fig( $v, $k );
				}
			}
			if ( $also ) {
				$out['numbers'] = array_merge( $out['numbers'], array_values( $also ) );
				$out['lines'][] = __( 'The same group:', 'zorderz' );
				$out['lines'][] = self::table( array_keys( $also ), array( array_values( $also ) ), array_fill( 0, count( $also ), true ) );
			}
		} elseif ( is_int( $total['value'] ?? null ) || is_float( $total['value'] ?? null ) ) {
			$out['numbers'][] = self::fig( $total['value'], $key );
			$out['lines'][]   = ( 'avg_job' === $key ? __( 'Average job across the groups shown', 'zorderz' ) : __( 'Total of the groups shown', 'zorderz' ) ) . ': ' . end( $out['numbers'] );
		}
		// the postal codes the question named, where the text shows them
		$spec = (array) ( $body['spec'] ?? array() );
		foreach ( (array) ( ( (array) ( $spec['filters'] ?? array() ) )['zips'] ?? array() ) as $z ) {
			if ( is_string( $z ) && 1 === preg_match( '/^\d{4,6}$/D', $z ) ) {
				$out['numbers'][] = $z;
			}
		}
		return self::done( $out, $body, 'ok' );
	}

	/**
	 * How every answer opens: the title (never a label: it may hold what was typed), then what was counted, Charts' own
	 * chips, each one a label. Chips with a number of three digits or more (a postal code, a year) go first, on a line of
	 * their own, so that none stands beside "Jobs" or "Paid invoices only".
	 */
	private static function head( array $body ): array {
		$out   = array( 'lines' => array(), 'numbers' => array(), 'labels' => array() );
		$title = self::label( $body['title'] ?? '' );
		if ( '' !== $title ) {
			$out['lines'][] = '**' . $title . '**';
		}
		$chips = array( array(), array() );
		foreach ( is_array( $body['chips'] ?? null ) ? $body['chips'] : array() as $c ) {
			$l = is_array( $c ) ? self::label( $c['label'] ?? '' ) : '';
			if ( '' !== $l ) {
				$chips[ preg_match( '/\d{3,}/', $l ) ? 0 : 1 ][] = $l;
				$out['labels'][] = $l;
			}
		}
		if ( $chips[0] ) {
			$out['lines'][] = __( 'Where and when:', 'zorderz' ) . ' ' . implode( ' · ', $chips[0] );
		}
		if ( $chips[1] ) {
			$out['lines'][] = __( 'What was counted:', 'zorderz' ) . ' ' . implode( ' · ', $chips[1] );
		}
		return $out;
	}

	/** How every answer ends: how recent the data is, the rule of the least group (once), and Charts' own fixed notes. */
	private static function done( array $out, array $body, string $status ): array {
		$min   = self::least( $body );
		$date  = self::day( is_array( $body['meta'] ?? null ) ? ( $body['meta']['date'] ?? '' ) : '' );
		$fixed = array();   // the notes Charts may write: no other words of the reply are passed on
		foreach ( defined( self::$door . '::NOTES' ) ? (array) constant( self::$door . '::NOTES' ) : array() as $n ) {
			if ( is_string( $n ) ) {
				$fixed[] = sprintf( $n, $min );
			}
		}
		$notes = 'ok' === $status ? array_values( array_intersect( array_filter( (array) ( $body['notes'] ?? array() ), 'is_string' ), $fixed ) ) : array();
		$end   = array();
		if ( '' !== $date ) {
			/* translators: %s: a date */
			$end[] = sprintf( __( 'Data through %s.', 'zorderz' ), $date );
		}
		if ( ! $notes || ( $fixed[0] ?? '' ) !== $notes[0] ) {   // the first of them is this very rule
			/* translators: %d: how many customers a group needs */
			$end[] = sprintf( __( 'A group of fewer than %d customers never has a figure here.', 'zorderz' ), $min );
		}
		if ( $end ) {
			$out['lines'][] = implode( ' ', $end );
		}
		foreach ( $notes as $n ) {
			$out['lines'][]  = '_' . $n . '_';
			$out['labels'][] = $n;
		}
		$text = implode( "\n\n", $out['lines'] );
		return array( 'text' => $text, 'numbers' => self::kept_numbers( $out['numbers'], $text ), 'labels' => self::kept_labels( $out['labels'], $text ), 'status' => $status );
	}

	/** "2026-06-14" as the business writes a date; '' for anything else. */
	private static function day( $v ): string {
		if ( ! is_string( $v ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $d ) || ! checkdate( (int) $d[2], (int) $d[3], (int) $d[1] ) ) {
			return '';
		}
		$format = class_exists( 'ZDZ_Business_Profile' ) ? (string) ZDZ_Business_Profile::date_text( 'M j, Y' ) : 'M j, Y';
		$noon   = gmmktime( 12, 0, 0, (int) $d[2], (int) $d[3], (int) $d[1] );
		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $noon, new DateTimeZone( 'UTC' ) ) : gmdate( $format, $noon );
	}

	/** A figure as the business writes it: money with its sign and cents, anything else without needless decimals. */
	private static function fig( $v, string $key ): string {
		$has = class_exists( 'ZDZ_Business_Profile' );
		if ( in_array( $key, array( 'revenue', 'avg_job' ), true ) ) {
			return $has ? (string) ZDZ_Business_Profile::money( (float) $v ) : ( $v < 0 ? '-$' : '$' ) . number_format( abs( (float) $v ), 2 );
		}
		$r      = round( (float) $v, 2 );
		$places = floor( $r ) === $r ? 0 : ( round( $r, 1 ) === $r ? 1 : 2 );
		return $has ? (string) ZDZ_Business_Profile::number( $r, $places ) : number_format( $r, $places );
	}

	/**
	 * A label as the chat writes it: one line, no angle brackets, and every character the chat reads as a mark (links,
	 * emphasis, headings, tables, an address by itself) with a backslash before it, so it is drawn as the plain words it is.
	 */
	public static function label( $v ): string {
		if ( ! is_string( $v ) || 1 !== preg_match( '//u', $v ) ) {
			return '';
		}
		$s = trim( (string) preg_replace( array( '/[\p{Cc}\p{Zl}\p{Zp}<>]+/u', '/\s{2,}/u' ), ' ', $v ) );
		return '' === $s || strlen( $s ) > 300 ? '' : (string) preg_replace( '/([\\\\`*_\[\]()!#|~:@.])/', '\\\\$1', $s );
	}

	/* ─────────────────────────── the figures, kept and given ─────────────────────────── */

	/** The form in which the kernel takes a number: "120", "1,234", "12,345.50", a money sign before it or none. */
	private static function is_number( $n ): bool {
		return is_string( $n ) && strlen( $n ) <= 32 && 1 === preg_match( '/\A\p{Sc}?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?\z/u', $n )
			&& ( 1 !== preg_match( '/\A\p{Sc}?0\d/u', $n ) || 1 === preg_match( '/\A0\d{3,5}\z/', $n ) );   // a leading zero only in a postal code
	}

	/** The numbers that stand in the text, in that form, once each. */
	private static function kept_numbers( array $numbers, string $text ): array {
		$out = array();
		foreach ( $numbers as $n ) {
			$n = is_int( $n ) ? (string) $n : $n;
			if ( self::is_number( $n ) && false !== strpos( $text, $n ) ) {
				$out[ $n ] = true;
			}
		}
		return array_slice( array_map( 'strval', array_keys( $out ) ), 0, self::MAX_NUMBERS );
	}

	/** The labels that stand in the text, as written, once each. */
	private static function kept_labels( array $labels, string $text ): array {
		$out = array();
		foreach ( $labels as $l ) {
			$l = is_int( $l ) ? (string) $l : $l;
			if ( is_string( $l ) && '' !== $l && trim( $l ) === $l && strlen( $l ) <= self::MAX_LABEL_BYTES && 1 === preg_match( '//u', $l ) && false !== strpos( $text, $l ) ) {
				$out[ $l ] = true;
			}
		}
		return array_slice( array_map( 'strval', array_keys( $out ) ), 0, self::MAX_LABELS );
	}

	/** Keep an answer's figures beside its chat, with whose it is and the hash of its text. */
	private static function remember( int $session_id, int $message_id, int $uid, string $text, array $numbers, array $labels ): void {
		if ( $session_id <= 0 || $message_id <= 0 || ( ! $numbers && ! $labels ) ) {
			return;
		}
		$all                = get_option( self::FIGS_OPT . $session_id, array() );
		$all                = is_array( $all ) ? $all : array();
		$all[ $message_id ] = array( 'u' => $uid, 'h' => md5( $text ), 'n' => $numbers, 'l' => $labels );
		ksort( $all );
		update_option( self::FIGS_OPT . $session_id, array_slice( $all, -self::FIGS_KEEP, null, true ), false );
	}

	/** Chats that are deleted take their kept figures with them. */
	public static function forget_sessions( array $session_ids ): void {
		foreach ( $session_ids as $id ) {
			if ( (int) $id > 0 ) {
				delete_option( self::FIGS_OPT . (int) $id );
			}
		}
	}

	/** An account is deleted: the figures kept beside its chats go too. */
	public static function forget_account( $uid = 0 ): void {
		global $wpdb;
		if ( (int) $uid > 0 && is_object( $wpdb ) && method_exists( $wpdb, 'get_col' ) ) {
			self::forget_sessions( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . ZANA_DB::sessions_table() . ' WHERE user_id = %d', (int) $uid ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the chat's own table name
		}
	}

	private static function carry( int $uid, string $action, string $text, array $numbers, array $labels ): void {
		if ( self::$carried_uid !== $uid ) {
			self::$carried     = array();
			self::$carried_uid = $uid;
		}
		if ( '' !== $text && ( $numbers || $labels ) && count( self::$carried[ $action ] ?? array() ) < self::FIGS_KEEP ) {
			self::$carried[ $action ][] = array( 'text' => $text, 'numbers' => $numbers, 'labels' => $labels );
		}
	}

	/**
	 * This reply carries a chat of $uid's as it is kept ($messages: ZANA_Chat::session_messages()). Each answer whose
	 * figures were kept for this very account, beside this very text, is noted for chat_figures().
	 */
	public static function carry_session( int $session_id, int $uid, array $messages, string $action ): void {
		if ( ! in_array( $action, self::REPLY_ACTIONS, true ) || ! self::active( $uid ) ) {
			return;
		}
		$all = get_option( self::FIGS_OPT . $session_id, array() );
		foreach ( is_array( $all ) ? $messages : array() as $m ) {
			$e = $all[ (int) ( $m['id'] ?? 0 ) ] ?? null;
			$t = $m['body'] ?? null;
			if ( is_array( $e ) && is_string( $t ) && 'assistant' === ( $m['role'] ?? '' ) && (int) ( $e['u'] ?? 0 ) === $uid && md5( $t ) === ( $e['h'] ?? '' ) ) {
				self::carry( $uid, $action, $t, (array) ( $e['n'] ?? array() ), (array) ( $e['l'] ?? array() ) );
			}
		}
	}

	/**
	 * For the kernel, while it masks this reply: this account's own totals answers in it, each { text: exactly as the
	 * reply holds it, numbers, labels: as written in it }. Only for the signed-in account, only for the action this
	 * request is, only while its chat is totals only; else array().
	 */
	public static function chat_figures( $uid, $action ): array {
		$uid    = (int) $uid;
		$action = is_string( $action ) ? $action : '';
		$asked  = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared with a fixed list only
		if ( $uid <= 0 || (int) get_current_user_id() !== $uid || $asked !== $action || ! in_array( $action, self::REPLY_ACTIONS, true ) || self::$carried_uid !== $uid || ! self::active( $uid ) ) {
			return array();
		}
		return array_map( function ( $c ) {
			return array( 'text' => $c['text'], 'numbers' => self::kept_numbers( $c['numbers'], $c['text'] ), 'labels' => self::kept_labels( $c['labels'], $c['text'] ) );
		}, self::$carried[ $action ] ?? array() );
	}

	/**
	 * Will the kernel's own output filter mask what this request prints? Then a reply with totals in it is left to that
	 * one pass: a second one would read the figures it kept as plain numbers.
	 */
	public static function kernel_masks(): bool {
		return function_exists( 'ob_list_handlers' ) && in_array( 'ZDZ_Privacy_View::filter_output', ob_list_handlers(), true );
	}
}
