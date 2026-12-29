<?php
/**
 * Zorderz Leads: the app for an account in Privacy View (the platform's ZDZ_Privacy_View).
 *
 * An administrator may put an account in Privacy View (an assistant's account, a demonstration, an outside contractor). Leads
 * stays closed to it until an administrator opens it (Zorderz settings, "Leads in Privacy View": option zl_privacy_view_mode):
 *
 *   off     closed (the default)
 *   tests   its own TEST searches, and what can be done with their leads
 *
 * WHAT IT MAY DO. The requests in FIELDS, each with only the fields listed there, and only on its own searches. Every search
 * it runs is a test, for everybody's customers; a full batch is a test of full size. So nothing it does creates anything in
 * the CRM, starts a cooldown, or shows up in a colleague's list or count (ZL_Lead_Groups and the search's last step hold that
 * themselves, by the search's own pv_test). At most MAX_PER_DAY searches a day. It gives a lead or a group to itself or to the
 * one administrator it may message, and its e-mails go to that administrator, marked TEST (ZL_Lead_Email).
 *
 * WHAT IT READS. guard() holds every reply back until code_reply() has built it again from known fields: a customer's name,
 * company, e-mail and phone are the platform's stand-ins; free text has the search's own names coded wherever they stand, then
 * goes through the platform's prose pass; a colleague is a staff code, itself "You". Postal codes, amounts, scores and dates
 * are kept; so are a lead's town, where its field holds nothing but a town, and the filters the account typed itself. When a
 * text cannot be coded, its words are not sent.
 *
 * This is the second wall. The platform's own gate, which knows the app only through the filters boot() answers, is the first.
 *
 * @package Zorderz\Leads
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZL_Privacy_View {

	const MODE_OPTION = 'zl_privacy_view_mode';
	const MODES       = array( 'off', 'tests' );
	const APP_ID      = 'leads';

	/** The only requests of this app the account may make, each with the only fields it may carry. */
	const FIELDS = array(
		'zl_widget_summary'        => array(),
		'zl_widget_batches'        => array(),
		'zl_start_background'      => array( 'salesperson', 'lookback_days', 'product_filter', 'city_zip_filter', 'spend_min', 'spend_max', 'is_test' ),
		'zl_poll_batch_progress'   => array( 'batch_id' ),
		'zl_get_batch_leads'       => array( 'batch_id' ),
		'zl_groups_list'           => array( 'scope' ),
		'zl_group_leads'           => array( 'group_id' ),
		'zl_file_group'            => array( 'batch_id', 'lead_ids', 'premise', 'owner_user_id' ),
		'zl_group_update'          => array( 'group_id', 'premise', 'owner_user_id', 'group_state' ),
		'zl_update_contact_status' => array( 'lead_id', 'contact_status', 'contact_notes', 'contact_channel' ),
		'zl_assign_leads'          => array( 'lead_ids', 'assignee_id' ),
		'zl_get_assignable_users'  => array(),
		'zl_delete_batch'          => array( 'batch_id' ),
		'zl_draft_email'           => array( 'lead_id', 'again' ),
		'zl_send_lead_email'       => array( 'lead_id', 'draft_id' ),   // its draft is read-only: the stored one is sent
		'zl_log_call'              => array( 'lead_id', 'outcome', 'note', 'callback_on' ),
	);

	/** Those whose replies hold free text about customers: the platform's second reader, when it is on, checks them too. */
	const READ_AGAIN = array( 'zl_widget_summary', 'zl_widget_batches', 'zl_get_batch_leads', 'zl_groups_list', 'zl_group_leads', 'zl_draft_email' );

	/** What its page may offer (ZL_Permissions' names): a button for each request above, and nothing else. */
	const FEATURES = array( 'can_generate_test', 'can_generate_full', 'can_edit_filters', 'can_filter_spend', 'can_mark_contacted', 'can_update_status', 'can_delete_batch', 'view_batch_history', 'view_lead_details', 'view_contact_info' );

	/** The fields that name a record or a person: digits only, never "2abc", "2.0" or "+2". */
	const ID_FIELDS = array( 'owner_user_id', 'assignee_id', 'group_id', 'batch_id', 'lead_id', 'draft_id' );

	/** Searches a day: each reads the billing system and asks the Ai. And the longest lookback the app offers, in days. */
	const MAX_PER_DAY  = 10;
	const MAX_LOOKBACK = ZL_Choices::ALL_HISTORY;
	const SLOT         = 'zl_pv_slot_';

	/** The most lead rows read for their names at once, and the newest searches listed. */
	const NAMES_MAX = 5000;
	const LIST_MAX  = 20;

	/** @var array|null the request whose reply is being held back: {action, uid} */
	private static $pending = null;
	/** @var string what a partial flush handed over before the end: held, never sent */
	private static $held = '';
	/** @var array batch id => its customers' names, this request */
	private static $names = array();
	/** @var array batch id => the filters its account typed, this request */
	private static $typed = array();

	/** Hooked as the app's classes load, before the platform judges a request. */
	public static function boot(): void {
		add_filter( 'zdz_privacy_view_allowed_ajax', array( __CLASS__, 'allowed_ajax' ) );
		add_filter( 'zdz_privacy_view_ajax_keys', array( __CLASS__, 'ajax_keys' ) );
		add_filter( 'zdz_privacy_view_allowed_apps', array( __CLASS__, 'allowed_apps' ) );
		add_filter( 'zdz_privacy_view_app_only', array( __CLASS__, 'allowed_apps' ) );
		add_filter( 'zdz_privacy_view_net_actions', array( __CLASS__, 'net_actions' ) );
		add_filter( 'zdz_privacy_view_app_phrases', array( __CLASS__, 'app_phrases' ) );
		add_filter( 'zdz_privacy_view_words', array( __CLASS__, 'words' ) );
		add_action( 'admin_init', array( __CLASS__, 'guard' ), 0 );
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'settings_row' ) );
	}

	/** Forget what this request worked out (tests). */
	public static function flush(): void {
		self::$names   = array();
		self::$typed   = array();
		self::$pending = null;
		self::$held    = '';
	}

	/* ─────────────────────────────── the switch and the lists ─────────────────────────────── */

	/** What an administrator opened. Anything unreadable is "off". */
	public static function mode(): string {
		$m = get_option( self::MODE_OPTION, 'off' );
		return in_array( $m, self::MODES, true ) ? $m : 'off';
	}

	/** Is this account (default: the signed-in one) in Privacy View? */
	private static function is_account( ?int $uid = null ): bool {
		return ZL_Lead_Groups::pv_on( null === $uid ? (int) get_current_user_id() : $uid );
	}

	/** Is it in Privacy View, and is Leads open to it? */
	public static function on( $uid = null ): bool {
		return 'tests' === self::mode() && self::is_account( null === $uid ? null : (int) $uid );
	}

	public static function allowed_ajax( $actions ) {
		$actions = is_array( $actions ) ? $actions : array();
		return 'off' === self::mode() ? $actions : array_values( array_unique( array_merge( $actions, array_keys( self::FIELDS ) ) ) );
	}

	public static function net_actions( $actions ) {
		$actions = is_array( $actions ) ? $actions : array();
		foreach ( 'off' === self::mode() ? array() : self::READ_AGAIN as $a ) {   // other apps' rows may be keyed: they stay as they are
			if ( ! in_array( $a, $actions, true ) ) {
				$actions[] = $a;
			}
		}
		return $actions;
	}

	public static function ajax_keys( $rows ) {
		$rows = is_array( $rows ) ? $rows : array();
		return 'off' === self::mode() ? $rows : self::FIELDS + $rows;
	}

	public static function allowed_apps( $apps ) {
		$apps = is_array( $apps ) ? $apps : array();
		return 'off' === self::mode() ? $apps : array_values( array_unique( array_merge( $apps, array( self::APP_ID ) ) ) );
	}

	/** The rights its page is told of; none while Leads is closed to it. Amounts only when its own role shows them. */
	public static function features( array $own ): array {
		return 'off' === self::mode() ? array() : array_merge( self::FEATURES, array_intersect( array( 'view_pricing' ), $own ) );
	}

	/** Whole phrases this app writes itself, so the platform does not take one for a name. */
	public static function app_phrases( $phrases ) {
		$phrases = is_array( $phrases ) ? $phrases : array();
		if ( 'off' === self::mode() ) {
			return $phrases;
		}
		$own = array( self::your_admin(), self::everybody(), __( 'Send TEST to your administrator', 'zorderz' ), __( 'All areas', 'zorderz' ), __( 'The site\'s copy', 'zorderz' ) );
		foreach ( array_keys( ZL_Lead_Calls::OUTCOMES ) as $o ) {
			$own[] = ZL_Lead_Calls::label( $o );
		}
		foreach ( $own as $p ) {   // two words or more, plain letters and a few marks, at most 60 characters
			if ( strlen( $p ) <= 60 && preg_match( '/\A[A-Za-z][A-Za-z ,.\'&\/()\-]*\z/', $p ) && false !== strpos( trim( $p ), ' ' ) ) {
				$phrases[] = $p;
			}
		}
		return array_values( array_unique( $phrases ) );
	}

	/** And the one word of its screen that would be. */
	public static function words( $in ) {
		$in = is_array( $in ) ? $in : array();
		if ( 'off' !== self::mode() ) {
			$in['words'] = array_merge( is_array( $in['words'] ?? null ) ? $in['words'] : array(), array( 'lookback' ) );
		}
		return $in;
	}

	/* ─────────────────────────────── words ─────────────────────────────── */

	private static function not_here(): string {
		return __( 'Not available in Privacy View.', 'zorderz' );
	}

	private static function only_own(): string {
		return __( 'In Privacy View, only your own test searches open.', 'zorderz' );
	}

	private static function only_pair(): string {
		return __( 'In Privacy View, leads and groups go only to you or your administrator.', 'zorderz' );
	}

	private static function hidden_words(): string {
		return __( 'Hidden in Privacy View', 'zorderz' );
	}

	private static function you(): string {
		return __( 'You', 'zorderz' );
	}

	private static function your_admin(): string {
		return __( 'Your administrator', 'zorderz' );
	}

	private static function everybody(): string {
		return __( 'All salespeople', 'zorderz' );
	}

	/** What the team sees its searches called. */
	public static function tag( string $date ): string {
		return __( 'TEST', 'zorderz' ) . ' · ' . __( 'Privacy View', 'zorderz' ) . ' · ' . $date;
	}

	/* ─────────────────────────────── its own ─────────────────────────────── */

	/** The one administrator the account works with, checked again every time; 0 when there is none. */
	public static function partner(): int {
		return class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'dm_partner' ) ? max( 0, (int) ZDZ_Privacy_View::dm_partner() ) : 0;
	}

	/** May the account give a lead or a group to $who: itself, or its administrator? */
	public static function pair_ok( int $who, int $uid ): bool {
		return $who > 0 && ( $who === $uid || $who === self::partner() );
	}

	/** Of these searches, the account's own. One read. */
	private static function own_ids( array $ids, int $uid ): array {
		global $wpdb;
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids || $uid <= 0 ) {
			return array();
		}
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare(
			"SELECT id FROM {$wpdb->prefix}zl_batches WHERE is_test = 1 AND pv_test = %d AND id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', $uid, ...$ids ) ) );
	}

	private static function is_own( int $batch_id, int $uid ): bool {
		return array( $batch_id ) === self::own_ids( array( $batch_id ), $uid );
	}

	/** Is every one of these leads in one of the account's own searches? */
	private static function leads_own( array $lead_ids, int $uid ): bool {
		global $wpdb;
		$lead_ids = array_values( array_unique( array_filter( array_map( 'intval', $lead_ids ) ) ) );
		if ( ! $lead_ids ) {
			return false;
		}
		return count( $lead_ids ) === (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads l INNER JOIN {$wpdb->prefix}zl_batches b ON b.id = l.batch_id
			 WHERE b.is_test = 1 AND b.pv_test = %d AND l.id IN (" . implode( ',', array_fill( 0, count( $lead_ids ), '%d' ) ) . ')', $uid, ...$lead_ids ) );
	}

	/**
	 * Take one of the day's searches, or say there is none left. One row of the options table each, written by INSERT IGNORE,
	 * so two started at once never take the same one. Yesterday's go as today's are taken. The filter may only lower the limit.
	 */
	public static function take_slot( int $uid ): bool {
		global $wpdb;
		if ( $uid <= 0 ) {
			return false;
		}
		$base = self::SLOT . $uid . '_';
		$day  = $base . current_time( 'Ymd' ) . '_';
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s", $wpdb->esc_like( $base ) . '%', $wpdb->esc_like( $day ) . '%' ) );
		$max = min( self::MAX_PER_DAY, max( 0, (int) apply_filters( 'zl_pv_max_per_day', self::MAX_PER_DAY ) ) );
		for ( $n = 1; $n <= $max; $n++ ) {
			if ( 1 === (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $day . $n, (string) time() ) ) ) {
				return true;
			}
		}
		return false;
	}

	public static function day_full(): string {
		/* translators: %d: a number of searches */
		return sprintf( __( 'In Privacy View, at most %d test searches run a day. Try again tomorrow.', 'zorderz' ), self::MAX_PER_DAY );
	}

	/* ─────────────────────────────── the wall ─────────────────────────────── */

	/**
	 * First of all on admin_init, so before any of the app's handlers. For the account: a request of this app that is not in
	 * FIELDS, or carries another field, or names what is not its own, ends here; every other one's reply is held back and
	 * built again (code_output()).
	 */
	public static function guard(): void {
		if ( ! self::is_account() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- read only to refuse a request, never to act on it; every handler checks the nonce itself
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? strtolower( trim( sanitize_text_field( wp_unslash( $_REQUEST['action'] ) ) ) ) : '';
		if ( ! wp_doing_ajax() ) {
			$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? strtolower( sanitize_text_field( wp_unslash( $_GET['page'] ) ) ) : '';
			if ( 0 === strpos( $page, 'zl' ) || 0 === strpos( $action, 'zl' ) ) {
				wp_die( esc_html( self::not_here() ), '', array( 'response' => 403 ) );
			}
			return;
		}
		if ( 0 !== strpos( $action, 'zl' ) ) {
			return;
		}
		$extra = isset( self::FIELDS[ $action ] ) ? array_diff( array_map( 'strval', array_keys( $_POST ) ), self::FIELDS[ $action ], array( 'action', 'nonce' ) ) : array( 'action' );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		$uid = (int) get_current_user_id();
		$why = ! self::on() || $extra ? self::not_here() : self::check( $action, $uid );
		if ( '' !== $why ) {
			wp_send_json_error( array( 'code' => 'zdz_privacy_view', 'message' => $why ), 403 );
		}
		self::$pending = array( 'action' => $action, 'uid' => $uid );
		self::$held    = '';
		ob_start( array( __CLASS__, 'code_output' ) );
	}

	/** One field of the request as text; null when it is there and is not text. */
	private static function field( string $k ): ?string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared with fixed values or read as digits, only to refuse the request; the handler checks the nonce
		$v = isset( $_POST[ $k ] ) ? wp_unslash( $_POST[ $k ] ) : '';
		return is_scalar( $v ) ? trim( (string) $v ) : null;
	}

	private static function id( string $k ): int {
		return (int) ZL_Lead_Groups::post_id( $k );
	}

	/** Why the account may not make this request; '' when it may. */
	private static function check( string $action, int $uid ): string {
		foreach ( self::ID_FIELDS as $k ) {
			if ( null === ZL_Lead_Groups::post_id( $k ) ) {
				return __( 'In Privacy View, records and people are given by number only.', 'zorderz' );
			}
		}
		$one_of = static function ( string $k, array $ok ): bool { return in_array( self::field( $k ), $ok, true ); };
		$owner  = self::id( 'owner_user_id' );
		switch ( $action ) {
			case 'zl_start_background':
				return $one_of( 'is_test', array( '0', '1' ) ) ? '' : self::not_here();
			case 'zl_poll_batch_progress':
			case 'zl_get_batch_leads':
			case 'zl_delete_batch':
				return self::is_own( self::id( 'batch_id' ), $uid ) ? '' : self::only_own();
			case 'zl_groups_list':
				return $one_of( 'scope', array( '', 'mine' ) ) ? '' : __( 'In Privacy View, only your own groups are listed.', 'zorderz' );
			case 'zl_group_leads':
				return self::is_own( self::id( 'group_id' ), $uid ) ? '' : self::only_own();
			case 'zl_file_group':
			case 'zl_group_update':
				if ( ! self::is_own( self::id( 'zl_file_group' === $action ? 'batch_id' : 'group_id' ), $uid ) ) {
					return self::only_own();
				}
				if ( $owner > 0 && ! self::pair_ok( $owner, $uid ) ) {
					return self::only_pair();
				}
				return $one_of( 'group_state', array( '', 'open', 'closed' ) ) ? '' : self::not_here();
			case 'zl_assign_leads':
				if ( ! self::pair_ok( self::id( 'assignee_id' ), $uid ) ) {
					return self::only_pair();
				}
				return self::leads_own( (array) ZL_Lead_Groups::parse_ids( (string) self::field( 'lead_ids' ) ), $uid ) ? '' : self::only_own();
			case 'zl_update_contact_status':
				if ( ! $one_of( 'contact_status', array( 'pending', 'contacted', 'skipped' ) ) || ! $one_of( 'contact_channel', array( '', 'phone', 'email' ) ) ) {
					return self::not_here();
				}
				return self::leads_own( array( self::id( 'lead_id' ) ), $uid ) ? '' : self::only_own();
			case 'zl_draft_email':
			case 'zl_send_lead_email':
			case 'zl_log_call':
				return self::leads_own( array( self::id( 'lead_id' ) ), $uid ) ? '' : self::only_own();
		}
		return '';
	}

	/* ─────────────────────────────── the replies ─────────────────────────────── */

	/**
	 * The output callback: the reply built again for the account, or a refusal; never the reply as it was. A clean drops what
	 * was written (the start of a search does that itself: its answer holds only the search's number and tag). A partial flush
	 * is held. Only the last call sends, once.
	 */
	public static function code_output( $buf, $phase = PHP_OUTPUT_HANDLER_FINAL ) {
		$p = self::$pending;
		if ( ! is_array( $p ) ) {
			return $buf;
		}
		if ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) {
			self::$held = '';
			return '';
		}
		if ( ! ( $phase & PHP_OUTPUT_HANDLER_FINAL ) ) {
			self::$held .= (string) $buf;
			return '';
		}
		$buf           = self::$held . (string) $buf;
		self::$held    = '';
		self::$pending = null;
		$closed        = (string) wp_json_encode( array( 'success' => false, 'data' => array( 'message' => self::not_here() ) ) );
		try {
			$j = json_decode( $buf, true );
			if ( ! is_array( $j ) || ! array_key_exists( 'success', $j ) ) {
				return $closed;
			}
			$out = wp_json_encode( array( 'success' => ! empty( $j['success'] ), 'data' => self::code_reply( $p['action'], $j['data'] ?? null, $p['uid'], ! empty( $j['success'] ) ) ) );
			return is_string( $out ) ? $out : $closed;
		} catch ( \Throwable $e ) {
			return $closed;
		}
	}

	/** One reply as the account is sent it: only known fields, each that could hold a person coded. */
	public static function code_reply( string $action, $d, int $uid, bool $ok = true ): array {
		if ( ! $ok ) {
			$said = is_array( $d ) ? ( $d['message'] ?? '' ) : $d;
			$out  = array( 'message' => is_string( $said ) && '' !== trim( $said ) ? self::prose( $said ) : self::not_here() );
			foreach ( array( 'unsure', 'closed' ) as $k ) {   // how its draft stands
				if ( is_array( $d ) && ! empty( $d[ $k ] ) ) {
					$out[ $k ] = true;
				}
			}
			return $out;
		}
		$d    = is_array( $d ) ? $d : array();
		$rows = static function ( $list ): array { return array_values( array_filter( (array) $list, 'is_array' ) ); };
		switch ( $action ) {
			case 'zl_widget_summary':
				// The business's counts are not the account's.
				return array_fill_keys( array( 'ready_to_email', 'not_contacted', 'new_this_week', 'contacted_this_week' ), 0 ) + array(
					'my_leads' => array( 'new_today' => 0, 'open_pending' => 0, 'total' => 0 ) );
			case 'zl_widget_batches':
				$list = array_map( static function ( $b ) use ( $uid ) { return self::code_batch( $b, $uid ); }, self::own_rows( $uid ) );
				return array( 'batches' => $list, 'total' => count( $list ), 'page' => 1, 'per_page' => max( 1, count( $list ) ), 'total_pages' => 1 );
			case 'zl_poll_batch_progress':
				return self::code_progress( $d, $uid );
			case 'zl_get_batch_leads':
				$b  = is_array( $d['batch'] ?? null ) ? $d['batch'] : array();
				$id = (int) ( $b['id'] ?? 0 );
				if ( ! self::is_own( $id, $uid ) ) {
					return array( 'leads' => array(), 'batch' => array(), 'can_file' => false );
				}
				$out = array( 'leads' => self::code_leads( $rows( $d['leads'] ?? array() ), $id ), 'batch' => self::code_batch( $b, $uid ), 'can_file' => ! empty( $d['can_file'] ) );
				return isset( $d['suggested_premise'] ) ? $out + array( 'suggested_premise' => self::premise( (string) $d['suggested_premise'], $id ) ) : $out;
			case 'zl_groups_list':
				$groups  = $rows( $d['groups'] ?? array() );
				$unfiled = $rows( $d['unfiled'] ?? array() );
				$own     = array_flip( self::own_ids( array_merge( array_column( $groups, 'id' ), array_column( $unfiled, 'id' ) ), $uid ) );
				$mine    = static function ( $r ) use ( $own ) { return isset( $own[ (int) ( $r['id'] ?? 0 ) ] ); };
				self::prime_names( array_keys( $own ) );
				return array(
					'groups'  => array_map( static function ( $g ) use ( $uid ) { return self::code_group( $g, $uid ); }, array_values( array_filter( $groups, $mine ) ) ),
					'unfiled' => array_map( static function ( $b ) {
						return array(
							'id'          => (int) $b['id'],
							'batch_tag'   => self::text( (string) ( $b['batch_tag'] ?? '' ), self::batch_names( (int) $b['id'] ) ),
							'status'      => self::word( $b['status'] ?? '' ),
							'total_leads' => (int) ( $b['total_leads'] ?? 0 ),
							'created_at'  => self::stamp( $b['created_at'] ?? '' ),
						);
					}, array_values( array_filter( $unfiled, $mine ) ) ),
					'scope'   => 'mine',
				);
			case 'zl_group_leads':
				$g  = is_array( $d['group'] ?? null ) ? $d['group'] : array();
				$id = (int) ( $g['id'] ?? 0 );
				if ( ! self::is_own( $id, $uid ) ) {
					return array( 'group' => array(), 'leads' => array() );
				}
				$names = self::batch_names( $id );
				$raw   = array_column( $rows( $d['leads'] ?? array() ), null, 'id' );
				$leads = self::code_leads( array_values( $raw ), $id );
				foreach ( $leads as $i => $l ) {
					$r = $raw[ $l['id'] ] ?? array();
					$a = (int) ( $r['assigned_user_id'] ?? 0 );
					$e = is_array( $r['last_event'] ?? null ) ? $r['last_event'] : null;
					$leads[ $i ] += array(
						'assigned_user_id' => self::pair_ok( $a, $uid ) ? $a : 0,
						'assigned_name'    => $a > 0 ? self::person( $a, $uid ) : '',
						'last_event'       => $e ? array( 'at' => self::stamp( $e['at'] ?? '' ), 'actor_name' => self::people_text( (string) ( $e['actor_name'] ?? '' ), $uid, $names ), 'detail' => self::people_text( (string) ( $e['detail'] ?? '' ), $uid, $names ) ) : null,
					);
				}
				return array( 'group' => self::code_group( $g, $uid ), 'leads' => $leads );
			case 'zl_group_update':
				return self::is_own( (int) ( $d['id'] ?? 0 ), $uid ) ? self::code_group( $d, $uid ) : array();
			case 'zl_file_group':
				$id = (int) ( $d['group_id'] ?? 0 );
				return array(
					'group_id'   => self::is_own( $id, $uid ) ? $id : 0,
					'filed'      => (int) ( $d['filed'] ?? 0 ),
					'dropped'    => (int) ( $d['dropped'] ?? 0 ),
					'already'    => (int) ( $d['already'] ?? 0 ),
					'crm'        => 'none',
					'premise'    => self::premise( (string) ( $d['premise'] ?? '' ), $id ),
					'owner_name' => self::people_text( (string) ( $d['owner_name'] ?? '' ), $uid, array() ),
				);
			case 'zl_update_contact_status':
				return array( 'updated' => ! empty( $d['updated'] ), 'writeback' => array( 'posted' => false, 'queued' => false, 'reason' => 'privacy_view' ), 'group' => self::word( $d['group'] ?? '' ) );
			case 'zl_assign_leads':
				return array( 'assigned' => (int) ( $d['assigned'] ?? 0 ) );
			case 'zl_get_assignable_users':
				// Exactly itself and its administrator, whatever the list held.
				$p     = self::partner();
				$users = array( array( 'id' => $uid, 'name' => self::you(), 'can_own_group' => true ) );
				return array( 'users' => $p > 0 && $p !== $uid ? array_merge( $users, array( array( 'id' => $p, 'name' => self::your_admin(), 'can_own_group' => true ) ) ) : $users );
			case 'zl_delete_batch':
				return array( 'deleted' => ! empty( $d['deleted'] ), 'lead_count' => (int) ( $d['lead_count'] ?? 0 ) );
			case 'zl_draft_email':
				return self::code_draft( $d, $uid );
			case 'zl_send_lead_email':
				return array( 'sent' => ! empty( $d['sent'] ), 'via' => 'test_admin', 'at' => self::stamp( $d['at'] ?? '' ), 'draft_id' => (int) ( $d['draft_id'] ?? 0 ), 'lead' => self::code_state( $d['lead'] ?? null, $uid ), 'group' => self::word( $d['group'] ?? '' ) );
			case 'zl_log_call':
				$o = (string) ( $d['outcome'] ?? '' );
				return array( 'logged' => ! empty( $d['logged'] ), 'outcome' => isset( ZL_Lead_Calls::OUTCOMES[ $o ] ) ? $o : '', 'lead' => self::code_state( $d['lead'] ?? null, $uid ), 'group' => self::word( $d['group'] ?? '' ) );
		}
		return array();
	}

	private static function code_progress( array $d, int $uid ): array {
		$id = (int) ( $d['batch_id'] ?? 0 );
		if ( ! self::is_own( $id, $uid ) ) {
			return array( 'message' => self::only_own(), 'status' => 'error', 'step' => 'error', 'pct' => 0 );
		}
		$out = array( 'batch_id' => $id, 'step' => self::word( $d['step'] ?? '' ), 'status' => self::word( $d['status'] ?? '' ), 'stalled' => ! empty( $d['stalled'] ) );
		foreach ( array( 'pct', 'elapsed_s', 'last_heartbeat_s', 'stall_threshold_s', 'updated', 'dead_after_s' ) as $k ) {
			if ( is_numeric( $d[ $k ] ?? null ) ) {
				$out[ $k ] = (int) $d[ $k ];
			}
		}
		if ( ! empty( $d['closed_out'] ) ) {
			$out['closed_out'] = true;
		}
		$names = self::batch_names( $id );
		$typed = self::typed( $id );
		$said  = (string) ( $d['message'] ?? '' );
		// A search that broke says why in another service's own words: the account is told only that it failed. (The two English
		// beginnings are on the searches of a site that had 1.x.)
		$out['message'] = ZL_Dashboard::is_stopped_words( $said ) || preg_match( '/^(Pipeline|Finalize) error: /', $said ) ? __( 'The search failed.', 'zorderz' ) : self::text( $said, $names, $typed );
		return $out;
	}

	/** A search as the account is sent it. */
	private static function code_batch( array $b, int $uid ): array {
		$id    = (int) ( $b['id'] ?? 0 );
		$names = self::batch_names( $id );
		$filed = ! empty( $b['filed'] ) || ! empty( $b['filed_at'] );
		$out   = array(
			'id'                 => $id,
			'status'             => self::word( $b['status'] ?? '' ),
			'is_test'            => 1,
			'assigned_to'        => '_ALL_',
			'assigned_label'     => self::everybody(),
			'total_leads'        => (int) ( $b['lead_count'] ?? $b['total_leads'] ?? 0 ),
			'contacted_count'    => (int) ( $b['contacted_count'] ?? 0 ),
			'created_at'         => self::stamp( $b['created_at'] ?? '' ),
			'filed'              => $filed,
			'filed_at'           => self::stamp( $b['filed_at'] ?? '' ),
			'owner_name'         => ! empty( $b['owner_user_id'] ) ? self::person( (int) $b['owner_user_id'], $uid ) : '',
			'can_file'           => ! $filed && 'complete' === (string) ( $b['status'] ?? '' ),
			'can_delete'         => ! in_array( (string) ( $b['status'] ?? '' ), array( 'running', 'generating' ), true ),
			'batch_tag'          => self::text( (string) ( $b['batch_tag'] ?? '' ), $names ),
			'ai_summary'         => self::text( (string) ( $b['ai_summary'] ?? '' ), $names ),
			'premise'            => self::premise( (string) ( $b['premise'] ?? '' ), $id ),
			'product_filter'     => sanitize_text_field( (string) ( $b['product_filter'] ?? '' ) ),    // its own words, given back
			'city_zip_filter'    => sanitize_text_field( (string) ( $b['city_zip_filter'] ?? '' ) ),
		);
		foreach ( array( 'lookback_days', 'spend_min', 'spend_max' ) as $k ) {
			if ( is_numeric( $b[ $k ] ?? null ) ) {
				$out[ $k ] = 0 + $b[ $k ];
			}
		}
		return $out;
	}

	/** Its newest searches, read by their owner: the page the handler made holds the business's newest, and its own fall off it. */
	private static function own_rows( int $uid ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT b.*, ( SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads l WHERE l.batch_id = b.id AND l.contact_status <> 'dropped' ) AS lead_count,
			        ( SELECT COUNT(*) FROM {$wpdb->prefix}zl_leads l WHERE l.batch_id = b.id AND l.contact_status = 'contacted' ) AS contacted_count
			 FROM {$wpdb->prefix}zl_batches b WHERE b.is_test = 1 AND b.pv_test = %d ORDER BY b.created_at DESC, b.id DESC LIMIT %d", $uid, self::LIST_MAX ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();
		self::prime_names( array_column( $rows, 'id' ) );
		return $rows;
	}

	/** A group as the account is sent it. */
	private static function code_group( array $g, int $uid ): array {
		$id    = (int) ( $g['id'] ?? 0 );
		$owner = (int) ( $g['owner_user_id'] ?? 0 );
		$out   = array(
			'id'              => $id,
			'premise'         => self::premise( (string) ( $g['premise'] ?? '' ), $id ),
			'is_test'         => 1,
			'created_by_name' => self::you(),
			'owner_user_id'   => self::pair_ok( $owner, $uid ) ? $owner : 0,
			'owner_name'      => $owner > 0 ? self::person( $owner, $uid ) : '',
			'filed_at'        => self::stamp( $g['filed_at'] ?? '' ),
			'closed'          => ! empty( $g['closed'] ),
			'view'            => 'all',
		);
		foreach ( array( 'total', 'open', 'contacted', 'skipped' ) as $k ) {
			$out[ $k ] = (int) ( $g[ $k ] ?? 0 );
		}
		if ( is_array( $g['how'] ?? null ) ) {   // its numbers, and the line made from them again: no words of the reply's own
			foreach ( array_keys( ZL_Lead_Groups::HOW_ZERO ) as $k ) {
				$out['how'][ $k ] = max( 0, (int) ( $g['how'][ $k ] ?? 0 ) );
			}
			$out['how']['text'] = ZL_Lead_Groups::how_text( $out['how'] );
		}
		return $out;
	}

	/** One search's leads: names, company, e-mail and phone as the platform's stand-ins, free text coded. */
	private static function code_leads( array $leads, int $batch_id ): array {
		$leads = array_values( array_filter( $leads, static function ( $l ) use ( $batch_id ) { return (int) ( $l['batch_id'] ?? 0 ) === $batch_id; } ) );
		$names = self::batch_names( $batch_id );
		foreach ( $leads as $l ) {
			$names = array_merge( $names, self::lead_names( $l ) );
		}
		$names = array_values( array_unique( $names ) );
		return array_map( static function ( $l ) use ( $names, $batch_id ) {
			$out = array(
				'id'               => (int) ( $l['id'] ?? 0 ),
				'batch_id'         => $batch_id,
				'first_name'       => self::customer_of( $l ),
				'last_name'        => '',
				'organization'     => '' !== trim( (string) ( $l['organization'] ?? '' ) ) ? self::stand_in( 'customer', (string) $l['organization'] ) : '',
				'email'            => '' !== trim( (string) ( $l['email'] ?? '' ) ) ? self::stand_in( 'email', (string) $l['email'] ) : '',
				'phone'            => '' !== trim( (string) ( $l['phone'] ?? '' ) ) ? self::stand_in( 'phone', (string) $l['phone'] ) : '',
				'territory'        => (string) preg_replace( '/[^A-Za-z0-9_]/', '', (string) ( $l['territory'] ?? '' ) ),
				'purchase_history' => self::code_history( $l['purchase_history'] ?? '', $names ),
				'score'            => is_numeric( $l['score'] ?? null ) ? 0 + $l['score'] : 0,
				'status'           => self::word( $l['status'] ?? '' ),
				'contact_status'   => self::word( $l['contact_status'] ?? '' ),
				'created_at'       => self::stamp( $l['created_at'] ?? '' ),
				'callback_on'      => self::stamp( $l['callback_on'] ?? '' ),
			);
			$out['city'] = self::town( (string) ( $l['city'] ?? '' ), $names );
			foreach ( array( 'purchase_summary', 'nutshell_interests', 'salesperson_notes', 'contact_notes' ) as $k ) {
				$out[ $k ] = self::text( (string) ( $l[ $k ] ?? '' ), $names );
			}
			return $out;
		}, $leads );
	}

	/** The purchase lines, as the lead's row keeps them (JSON text): date, name, description, quantity, amount. */
	private static function code_history( $raw, array $names ): string {
		$items = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		$out   = array();
		foreach ( is_array( $items ) ? array_filter( $items, 'is_array' ) : array() as $it ) {
			$out[] = array(
				'date'        => self::stamp( $it['date'] ?? '' ),
				'name'        => self::text( (string) ( $it['name'] ?? '' ), $names ),
				'description' => self::text( (string) ( $it['description'] ?? '' ), $names ),
				'qty'         => is_numeric( $it['qty'] ?? null ) ? 0 + $it['qty'] : 0,
				'amount'      => is_numeric( $it['amount'] ?? null ) ? 0 + $it['amount'] : 0,
			);
		}
		return (string) wp_json_encode( $out, JSON_UNESCAPED_UNICODE );   // text inside a text: the platform reads it again, stand-ins and all
	}

	/** A draft: the lead's own names and its search's coded in it, "To" its stand-ins, read-only, and Send to its administrator. */
	private static function code_draft( array $d, int $uid ): array {
		global $wpdb;
		$id   = (int) ( $d['lead_id'] ?? 0 );
		$lead = self::leads_own( array( $id ), $uid ) ? $wpdb->get_row( $wpdb->prepare( "SELECT id, batch_id, first_name, last_name, organization, email FROM {$wpdb->prefix}zl_leads WHERE id = %d", $id ), ARRAY_A ) : null;
		if ( ! is_array( $lead ) ) {
			return array( 'message' => self::only_own() );
		}
		$names = array_values( array_unique( array_merge( self::lead_names( $lead ), self::batch_names( (int) $lead['batch_id'] ) ) ) );
		$send  = is_array( $d['send'] ?? null ) ? $d['send'] : array();
		$uniq  = is_array( $d['unique'] ?? null ) ? $d['unique'] : array();
		return array(
			'draft_id'    => (int) ( $d['draft_id'] ?? 0 ),
			'lead_id'     => $id,
			'subject'     => self::text( (string) ( $d['subject'] ?? '' ), $names ),
			'body'        => self::text( (string) ( $d['body'] ?? '' ), $names ),
			'to_label'    => self::customer_of( $lead ) . ' <' . self::stand_in( 'email', (string) $lead['email'] ) . '>',
			'send'        => array( 'ready' => ! empty( $send['ready'] ), 'why' => empty( $send['ready'] ) ? self::prose( (string) ( $send['why'] ?? '' ) ) : '', 'label' => __( 'Send TEST to your administrator', 'zorderz' ) ),
			'mail_app'    => false,
			'heads_up'    => null,
			'read_only'   => true,
			'unique'      => array( 'compared' => (int) ( $uniq['compared'] ?? 0 ), 'retried' => ! empty( $uniq['retried'] ), 'close' => ! empty( $uniq['close'] ) ),
			'voice_state' => self::word( $d['voice_state'] ?? '' ),
			'rules_used'  => 0,
			'learns'      => false,
		);
	}

	/** A lead's state after a send or a call: its number (only its own), its status and its call-back day. */
	private static function code_state( $l, int $uid ): array {
		$l  = is_array( $l ) ? $l : array();
		$id = (int) ( $l['id'] ?? 0 );
		return array( 'id' => self::leads_own( array( $id ), $uid ) ? $id : 0, 'contact_status' => self::word( $l['contact_status'] ?? '' ), 'callback_on' => self::stamp( $l['callback_on'] ?? '' ) );
	}

	/* ─────────────────────────────── the coding ─────────────────────────────── */

	/** A colleague as the account reads them: itself, its administrator, or a staff code. */
	private static function person( int $who, int $uid ): string {
		if ( $who === $uid ) {
			return self::you();
		}
		if ( $who === self::partner() ) {
			return self::your_admin();
		}
		try {
			return (string) ZDZ_Privacy_View::staff( $who );
		} catch ( \Throwable $e ) {
			return self::hidden_words();
		}
	}

	/** A line about people: the account's own name and its administrator's in words, then as any text (which codes everyone else). */
	private static function people_text( string $s, int $uid, array $names ): string {
		$swap = array();
		foreach ( array( $uid => self::you(), self::partner() => self::your_admin() ) as $id => $word ) {
			$u = $id > 0 ? get_userdata( $id ) : null;
			$n = $u ? trim( (string) $u->display_name ) : '';
			if ( mb_strlen( $n ) >= 2 ) {
				$swap[ $n ] = $word;
			}
		}
		uksort( $swap, static function ( $a, $b ) { return mb_strlen( (string) $b ) <=> mb_strlen( (string) $a ); } );
		foreach ( $swap as $n => $word ) {
			$s = (string) preg_replace( self::whole( (string) $n ), $word, $s );
		}
		return self::text( $s, $names );
	}

	/** What a lead's customer is called: one stand-in for the person, else for the company, else for the lead. */
	private static function customer_of( array $l ): string {
		$who = trim( trim( (string) ( $l['first_name'] ?? '' ) ) . ' ' . trim( (string) ( $l['last_name'] ?? '' ) ) );
		$who = '' !== $who ? $who : trim( (string) ( $l['organization'] ?? '' ) );
		return self::stand_in( 'customer', '' !== $who ? $who : 'lead ' . (int) ( $l['id'] ?? 0 ) );
	}

	/** The words of a lead that name its customer. */
	private static function lead_names( array $l ): array {
		$get = static function ( string $k ) use ( $l ): string { return trim( (string) ( $l[ $k ] ?? '' ) ); };
		return array_values( array_unique( array_filter( array( trim( $get( 'first_name' ) . ' ' . $get( 'last_name' ) ), $get( 'organization' ), $get( 'first_name' ), $get( 'last_name' ) ), static function ( $n ) { return mb_strlen( $n ) >= 2; } ) ) );
	}

	/** One search's customers, from its own rows (dropped ones too: a summary may name them). */
	public static function batch_names( int $batch_id ): array {
		if ( $batch_id > 0 && ! isset( self::$names[ $batch_id ] ) ) {
			self::prime_names( array( $batch_id ) );
		}
		return self::$names[ $batch_id ] ?? array();
	}

	/** The same for many searches in one read. */
	public static function prime_names( array $batch_ids ): void {
		global $wpdb;
		$ids = array_values( array_diff( array_unique( array_filter( array_map( 'intval', $batch_ids ) ) ), array_keys( self::$names ) ) );
		if ( ! $ids ) {
			return;
		}
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT batch_id, first_name, last_name, organization FROM {$wpdb->prefix}zl_leads WHERE batch_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') LIMIT %d', ...array_merge( $ids, array( self::NAMES_MAX ) ) ), ARRAY_A );
		if ( is_array( $rows ) && count( $rows ) >= self::NAMES_MAX && count( $ids ) > 1 ) {
			array_map( static function ( $id ) { self::prime_names( array( $id ) ); }, $ids );   // cut short: one at a time, so no list is partial
			return;
		}
		$by = array_fill_keys( $ids, array() );
		foreach ( (array) $rows as $r ) {
			$by[ (int) $r['batch_id'] ] = array_merge( $by[ (int) $r['batch_id'] ] ?? array(), self::lead_names( $r ) );
		}
		foreach ( $by as $id => $names ) {
			self::$names[ $id ] = array_values( array_unique( $names ) );
		}
	}

	/** The filters the account typed for this search, longest first: its own words, which it is not kept from. */
	public static function typed( int $batch_id ): array {
		if ( $batch_id > 0 && ! isset( self::$typed[ $batch_id ] ) ) {
			$b    = ZL_Lead_Groups::batch( $batch_id );
			$own  = is_array( $b ) && ZL_Lead_Groups::is_account_row( $b ) ? array_merge( array( (string) $b['product_filter'] ), explode( ',', (string) $b['city_zip_filter'] ) ) : array();
			$own  = array_values( array_unique( array_filter( array_map( 'trim', $own ), static function ( $w ) { return mb_strlen( $w ) >= 3; } ) ) );
			usort( $own, static function ( $a, $b ) { return mb_strlen( $b ) <=> mb_strlen( $a ); } );
			self::$typed[ $batch_id ] = $own;
		}
		return self::$typed[ $batch_id ] ?? array();
	}

	/** A group's name: made of its own filters, or typed since by whoever may rename it. */
	private static function premise( string $s, int $batch_id ): string {
		return self::text( $s, self::batch_names( $batch_id ), self::typed( $batch_id ) );
	}

	/** An email address, and a link: each says whose it is, in parts no list of names holds ("r.k@", "/r-k"). */
	const ADDRESS = '/[^\s<>"\'(),;:]+@[^\s<>"\'(),;:]+\.[\p{L}\p{N}\-]{2,}/u';
	const LINK    = '~(?:\b(?:https?://|www\.)|\b(?:[\p{L}\p{N}\-]+\.)+(?:com|net|org|info|biz|co|io|us|uk|ca|au|nz|eu|de|fr|es)\b/?)(?:[^\s<>"\']*[^\s<>"\'.,;:!?)])?~iu';

	/**
	 * Free text: addresses and links coded whole, then these names wherever they stand, then the platform's prose pass.
	 * $typed: words the account typed itself, set aside first (as characters no pass reads) and given back as they stood,
	 * whoever has the same name.
	 */
	public static function text( string $s, array $names, array $typed = array() ): string {
		if ( '' === trim( $s ) ) {
			return '';
		}
		$aside = array();
		foreach ( $typed as $w ) {
			$s = (string) preg_replace_callback( self::whole( (string) $w ), static function ( $m ) use ( &$aside ) {
				$mark           = mb_chr( 0xF0000 + count( $aside ), 'UTF-8' );
				$aside[ $mark ] = $m[0];
				return $mark;
			}, $s );
		}
		// Before the names: with one of them coded inside it, no pass would know the rest for an address.
		$s = (string) preg_replace_callback( self::ADDRESS, static function ( $m ) { return self::stand_in( 'email', $m[0] ); }, $s );
		$s = (string) preg_replace( self::LINK, '[' . __( 'link', 'zorderz' ) . ']', $s );
		usort( $names, static function ( $a, $b ) { return mb_strlen( (string) $b ) <=> mb_strlen( (string) $a ); } );
		foreach ( $names as $n ) {
			$n = trim( (string) $n );
			if ( mb_strlen( $n ) >= 2 ) {
				$s = (string) preg_replace_callback( self::whole( $n ), static function () use ( $n ) { return self::stand_in( 'customer', $n ); }, $s );
			}
		}
		$s = self::prose( $s );
		return $aside ? strtr( $s, $aside ) : $s;
	}

	/**
	 * A lead's town, from the field that holds it ("Springfield, XX 12345"). Kept when that is all it holds: a town of one to
	 * four words, a region's code, a postal code. Anything else is free text, and so is what reads like a person: a name of
	 * this search's customers, or a first name before a surname.
	 */
	private static function town( string $s, array $names ): string {
		$s = trim( (string) preg_replace( '/\s+/u', ' ', $s ) );
		if ( ! preg_match( '/^(\p{L}[\p{L}\'’.-]*(?: \p{L}[\p{L}\'’.-]*){0,3})?(?:, ?\p{Lu}{2,3})?(?:,? ?\b[A-Z0-9-]*\d[A-Z0-9-]*(?: [A-Z0-9]{2,5})?)?$/u', $s, $m ) ) {
			return self::text( $s, $names );
		}
		$w      = explode( ' ', $m[1] ?? '' );
		$is     = static function ( string $word, string $kind ): bool { return ! empty( ZDZ_Privacy_View::word_class( $word )[ $kind ] ); };
		$person = count( $w ) > 1 && $is( $w[0], 'cf' ) && $is( (string) end( $w ), 'cl' );
		foreach ( $names as $n ) {
			$person = $person || preg_match( self::whole( (string) $n ), $s );
		}
		return $person ? self::text( $s, $names ) : $s;
	}

	/** A name as a pattern: as whole words, in any case, whatever space is between them. */
	private static function whole( string $name ): string {
		return '/(?<![\p{L}\p{N}])' . preg_replace( '/\s+/u', '\\s+', preg_quote( $name, '/' ) ) . '(?![\p{L}\p{N}])/iu';
	}

	/** The platform's prose pass. When it cannot run, none of the words are sent. */
	private static function prose( string $s ): string {
		if ( '' === trim( $s ) ) {
			return '';
		}
		try {
			return (string) ZDZ_Privacy_View::mask_prose( $s );
		} catch ( \Throwable $e ) {
			return self::hidden_words();
		}
	}

	/** The platform's stand-in for a customer, an e-mail address or a phone; words that name nobody when it cannot be made. */
	private static function stand_in( string $what, string $v ): string {
		try {
			return (string) ( 'customer' === $what ? ZDZ_Privacy_View::customer( $v ) : ( 'email' === $what ? ZDZ_Privacy_View::email( $v ) : ZDZ_Privacy_View::phone( $v ) ) );
		} catch ( \Throwable $e ) {
			return self::hidden_words();
		}
	}

	/** One of the app's own words: a state, a step. */
	private static function word( $v ): string {
		return is_scalar( $v ) ? (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $v ) ) : '';
	}

	/** A day or a time, or ''. */
	private static function stamp( $v ): string {
		$v = is_scalar( $v ) ? trim( (string) $v ) : '';
		return preg_match( '/^\d{4}-\d\d-\d\d(?:[ T]\d\d:\d\d(?::\d\d)?)?$/', $v ) ? $v : '';
	}

	/* ─────────────────────────────── the setting ─────────────────────────────── */

	public static function register_setting(): void {
		register_setting( 'zdz_core_settings_group', self::MODE_OPTION, array(
			'type'              => 'string',
			'default'           => 'off',
			'sanitize_callback' => array( __CLASS__, 'clean_mode' ),
		) );
	}

	public static function clean_mode( $v ): string {
		return in_array( $v, self::MODES, true ) ? $v : 'off';
	}

	public static function settings_row(): void {
		$mode = self::mode();
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Leads in Privacy View', 'zorderz' ); ?></th>
			<td>
				<select name="<?php echo esc_attr( self::MODE_OPTION ); ?>">
					<option value="off" <?php selected( 'off' === $mode ); ?>><?php esc_html_e( 'Off', 'zorderz' ); ?></option>
					<option value="tests" <?php selected( 'tests' === $mode ); ?>><?php esc_html_e( 'Its own test searches', 'zorderz' ); ?></option>
				</select>
				<p class="description"><?php esc_html_e( 'Whether an account in Privacy View may open Leads. It runs test searches on real customers and sees them with made-up names, emails and phones; it can file, call and draft emails for them. Nothing it does reaches the CRM or a customer: its emails go to its administrator, marked TEST.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php
	}
}

ZL_Privacy_View::boot();
