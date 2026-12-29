<?php
/**
 * ZNOTE_Privacy_View - Notes for an account in Privacy View (the platform's ZDZ_Privacy_View).
 *
 * Notes stays closed to such an account until an administrator opens it (Zorderz, Settings, "Notes in Privacy View":
 * option znote_privacy_view_mode, off by default). Opened, THE ACCOUNT MAY
 *   read    its own notes, its Today list and the notes on a Project it may already open. Each is coded here before it
 *           leaves: the words through the platform's prose pass, with that Project's own customer and street coded first
 *           whatever their case; a street and a teammate as codes; no user id, no town, no place and no marketing. The
 *           platform's own pass runs on top. If the coder cannot run, the words are not sent at all;
 *   write   only its OWN notes, only on a Project an administrator marked as a test or on no job: add, edit, remove, who
 *           sees it, when, Done. Its own words come back as it wrote them.
 * IT MAY NOT send a place, have a note put on a job by where it was written or by a name it said (either would confirm a
 * guess about a customer), move a note to a job, or touch anyone else's note, whatever its role.
 *
 * The app tells the platform about exactly ACTIONS and their fields; guard() refuses every other request of this app
 * itself, before any handler runs, in case that list is ever widened.
 *
 * @package Zorderz\Notes
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZNOTE_Privacy_View {

	/** off | on: whether Notes is open to an account in Privacy View. */
	const MODE_OPTION = 'znote_privacy_view_mode';

	/** The only requests of this app the account may make, each with the only fields it may carry. */
	const ACTIONS = array(
		'znote_today'       => array(),
		'znote_mine'        => array( 'pg' ),   // not "page": other code reads that name on admin_init
		'znote_for_project' => array( 'project_id' ),
		'znote_one'         => array( 'id' ),
		'znote_done'        => array( 'id', 'done' ),
		'znote_add'         => array( 'body', 'origin', 'project_id' ),
		'znote_edit'        => array( 'id', 'body' ),
		'znote_remove'      => array( 'id' ),
		'znote_set_share'   => array( 'id', 'share' ),
		'znote_set_when'    => array( 'id', 'kind', 'date' ),
		'znote_remind'      => array( 'words', 'project_id' ),
	);

	/** Fields of a reply whose one-word value is this app's own word ("share": "job"), never anybody's. */
	const OWN_VALUE_KEYS = array( 'kind', 'why', 'share', 'fix', 'due', 'need', 'who' );

	private static $booted = false;

	/** Hooked as the app's file loads: the platform's gate asks before any app has started. */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		add_filter( 'zdz_privacy_view_allowed_apps', array( __CLASS__, 'allowed_apps' ) );
		add_filter( 'zdz_privacy_view_allowed_ajax', array( __CLASS__, 'allowed_ajax' ) );
		add_filter( 'zdz_privacy_view_ajax_keys', array( __CLASS__, 'ajax_keys' ) );
		add_filter( 'zdz_privacy_view_net_actions', array( __CLASS__, 'net_actions' ) );
		add_filter( 'zdz_privacy_view_net_value_keys', array( __CLASS__, 'net_value_keys' ) );
		add_filter( 'zdz_privacy_view_app_phrases', array( __CLASS__, 'app_phrases' ) );
		add_action( 'admin_init', array( __CLASS__, 'guard' ), 0 );   // admin-ajax.php runs this before the request's own handler
	}

	/* ------------------------------------------------------------------------------------------- the switch and the lists */

	/** Has an administrator opened Notes to accounts in Privacy View? Anything unreadable is no. */
	public static function open(): bool {
		return 'on' === get_option( self::MODE_OPTION, 'off' );
	}

	/** Is the signed-in person (or $uid) an account in Privacy View? When that cannot be asked, yes: the stricter answer. */
	public static function on( $uid = null ): bool {
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'is_on' ) ) {
			return false;   // no such accounts here
		}
		try {
			return (bool) ( null === $uid ? ZDZ_Privacy_View::is_on() : ZDZ_Privacy_View::is_on( (int) $uid ) );
		} catch ( \Throwable $e ) {
			return true;
		}
	}

	public static function allowed_apps( $apps ) {
		$apps = is_array( $apps ) ? $apps : array();
		if ( self::open() && ! in_array( ZNOTE_APP_ID, $apps, true ) ) {
			$apps[] = ZNOTE_APP_ID;
		}
		return $apps;
	}

	public static function allowed_ajax( $actions ) {
		$actions = is_array( $actions ) ? $actions : array();
		return self::open() ? array_values( array_unique( array_merge( $actions, array_keys( self::ACTIONS ) ) ) ) : $actions;
	}

	public static function ajax_keys( $rows ) {
		$rows = is_array( $rows ) ? $rows : array();
		return self::open() ? array_merge( $rows, self::ACTIONS ) : $rows;
	}

	/** Every reply is read by the platform's second reader too; an object marked "mine" holds the account's own words. */
	public static function net_actions( $actions ) {
		$actions = is_array( $actions ) ? $actions : array();
		if ( self::open() ) {
			foreach ( array_keys( self::ACTIONS ) as $a ) {
				$actions[ $a ] = array( 'own' => true );
			}
		}
		return $actions;
	}

	public static function net_value_keys( $keys ) {
		$keys = is_array( $keys ) ? $keys : array();
		return self::open() ? array_values( array_unique( array_merge( $keys, self::OWN_VALUE_KEYS ) ) ) : $keys;
	}

	/** Whole phrases this app writes itself, so a customer whose surname is one of their words is no reason to code them. */
	public static function app_phrases( $phrases ) {
		$phrases = is_array( $phrases ) ? $phrases : array();
		if ( self::open() ) {
			$phrases[] = ZNOTE_Notes::when_words( array( 'when_kind' => 'next_visit' ), null );
			$phrases[] = self::hidden();
		}
		return $phrases;
	}

	/* ------------------------------------------------------------------------------------------- the app's own lock */

	/** For the account, any request of this app that is not one of ACTIONS (or any at all while Notes is closed to it) ends here. */
	public static function guard(): void {
		$ajax = ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() );
		if ( ! $ajax ) {
			return;
		}
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( wp_unslash( $_REQUEST['action'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read only to refuse the request, never to act on it; reduced to letters, digits, "_" and "-" here
		if ( 0 !== strpos( $action, 'znote' ) || ! self::on() ) {
			return;
		}
		if ( ! self::open() || ! isset( self::ACTIONS[ $action ] ) ) {
			wp_send_json_error( array( 'code' => 'zdz_privacy_view', 'message' => __( 'Not available in Privacy View.', 'zorderz' ) ), 403 );
		}
	}

	/** Why a write was refused. */
	public static function only_tests(): string {
		return __( 'In Privacy View, notes can be written only on a Project marked as a test, or on no job.', 'zorderz' );
	}

	/** In place of words that could not be coded. */
	private static function hidden(): string {
		return __( 'Hidden in Privacy View', 'zorderz' );
	}

	/** May the account write a note on this Project ('' for no job)? Only one an administrator marked as a test, that it may open. */
	public static function may_write_on( string $pid, int $uid ): bool {
		if ( '' === $pid ) {
			return true;
		}
		$p = ZNOTE_Notes::project( $pid, $uid );
		return is_array( $p ) && true === ( $p['marked_test'] ?? null );   // the mark itself, never a name that reads like a test
	}

	/** May the account change this note: its own, on a test Project or on no job? */
	public static function may_change( array $r, int $uid ): bool {
		return (int) $r['author_id'] === $uid && self::may_write_on( ZNOTE_Notes::job_of( $r ), $uid );
	}

	/* ------------------------------------------------------------------------------------------- coding */

	/** A street as its code; '' when it cannot be coded. */
	public static function street( string $label ): string {
		if ( '' === $label ) {
			return '';
		}
		try {
			return (string) ZDZ_Privacy_View::street( $label );
		} catch ( \Throwable $e ) {
			return '';
		}
	}

	/** A note as the account is sent it. Anyone else's words are coded; its own come back as it wrote them. */
	public static function code_view( array $v, int $uid ): array {
		$pid = is_array( $v['anchor'] ?? null ) ? (string) ( $v['anchor']['id'] ?? '' ) : '';
		if ( empty( $v['mine'] ) ) {
			try {
				$v['body']   = self::coded_words( (string) ( $v['body'] ?? '' ), $pid, $uid );
				$v['author'] = (string) ZDZ_Privacy_View::staff( (int) ( $v['author_id'] ?? 0 ) );
			} catch ( \Throwable $e ) {
				$v['body']   = self::hidden();
				$v['author'] = __( 'Staff', 'zorderz' );
			}
		}
		if ( is_array( $v['anchor'] ?? null ) ) {
			$v['anchor']['label'] = self::street( (string) ( $v['anchor']['label'] ?? '' ) );
			$v['anchor']['city']  = '';
		}
		$v['author_id'] = 0;
		$v['fix']       = '';
		$v['mkt']       = null;
		return $v;
	}

	/**
	 * Somebody's words: whole e-mail addresses and links first (a name coded inside one would leave the rest of it readable),
	 * then that Project's own customer and street, whatever their case, then the platform's prose pass.
	 */
	private static function coded_words( string $s, string $pid, int $uid ): string {
		if ( '' === trim( $s ) ) {
			return $s;
		}
		$s    = (string) ZDZ_Privacy_View::whole_addresses( $s );
		$w    = '' !== $pid ? apply_filters( 'zdz_notes_project_words_to_code', null, $pid, $uid ) : null;
		$swap = array();
		foreach ( is_array( $w ) ? (array) ( $w['streets'] ?? array() ) : array() as $x ) {
			$swap[] = array( trim( (string) $x ), 'street' );
		}
		foreach ( is_array( $w ) ? (array) ( $w['names'] ?? array() ) : array() as $x ) {
			$swap[] = array( trim( (string) $x ), 'customer' );
		}
		usort( $swap, static function ( $a, $b ) { return strlen( $b[0] ) <=> strlen( $a[0] ); } );   // the longest first
		foreach ( $swap as $x ) {
			if ( '' === $x[0] ) {
				continue;
			}
			$code = (string) call_user_func( array( 'ZDZ_Privacy_View', $x[1] ), $x[0] );
			$pat  = '/(?<![\p{L}\p{N}])' . preg_replace( '/\s+/', '\\s+', preg_quote( $x[0], '/' ) ) . '(?![\p{L}\p{N}])/iu';
			$next = preg_replace_callback( $pat, static function () use ( $code ) { return $code; }, $s );
			if ( null === $next ) {
				return self::hidden();   // words the pattern cannot read are not sent
			}
			$s = $next;
		}
		return (string) ZDZ_Privacy_View::mask_prose( $s );
	}
}
