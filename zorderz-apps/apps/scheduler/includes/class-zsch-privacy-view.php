<?php
/**
 * ZSCH_Privacy_View — the week board and the booking sheet for an account in
 * Privacy View (the platform's ZDZ_Privacy_View).
 *
 * An administrator may put an account in Privacy View (an assistant's account, a
 * demonstration, an outside contractor). The Schedule stays closed to it until an
 * administrator opens it (Zorderz settings, "Schedule in Privacy View": option
 * zsch_privacy_view_mode):
 *
 *   off    closed (the default)
 *   look   the week board, coded, and nothing else
 *   book   the board, and booking on TEST Projects only
 *
 * The platform refuses such an account every REST call that writes, so the page
 * asks through six admin-ajax actions, each with exactly the fields listed in
 * FIELDS. The app tells the platform about them on its own filters, and only while
 * the switch says so. Everyone else is unaffected: each action refuses anyone who
 * is NOT in Privacy View, and guard() refuses the account every route of this app,
 * as a second wall behind the platform's.
 *
 * WHERE THE ACCOUNT MAY WRITE. Only on a test Project: one Jobs says an
 * administrator marked as a test, one whose customer carries the business's test
 * mark, or one whose bundle is the account's own test. And only for itself or the
 * one administrator it may message. Not known is no.
 *
 * WHAT IT READS is coded here, where the data is, before the platform reads the
 * reply again:
 *   people        the account is "You", its administrator "Your administrator", anyone else their
 *                 staff pseudonym;
 *   the sheet     offers only those two; why a day is suggested is not sent;
 *   the board     a visit on a test Project keeps its street and town; any other
 *                 linked visit is its Project's code alone; anything else goes
 *                 through the platform's prose pass; work without a visit and
 *                 suggested days are test Projects' only.
 * When the coder is missing or refuses a text, the words are not sent.
 *
 * @package Zorderz\Scheduler
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZSCH_Privacy_View {

	const MODE_OPTION = 'zsch_privacy_view_mode';
	const MODES       = array( 'off', 'look', 'book' );
	const NONCE       = 'zsch_pv';

	/** The only requests of this app the account may make, each with the only fields it may carry. */
	const FIELDS = array(
		'zsch_pv_board'   => array( 'start', 'days' ),
		'zsch_pv_options' => array( 'ns', 'ref', 'appt' ),
		'zsch_pv_days'    => array( 'user_ids', 'from', 'count', 'exclude' ),
		// "sheet", not "token": a sign-in handler on init may read that name
		'zsch_pv_book'    => array( 'sheet', 'date', 'start', 'end', 'crew', 'note', 'client_request_id', 'shown_date', 'shown_start', 'shown_end' ),
		'zsch_pv_move'    => array( 'id', 'date', 'start', 'end', 'crew', 'client_request_id' ),
		'zsch_pv_cancel'  => array( 'id' ),
	);

	/** What "look" opens; "book" opens all of FIELDS. */
	const LOOKS = array( 'zsch_pv_board' );

	/** The ones that change something, and count against the hourly limit. */
	const WRITES = array( 'zsch_pv_book', 'zsch_pv_move', 'zsch_pv_cancel' );

	/** Is this Project a test one? Kept for the request, by Project and account. */
	private static $test = array();

	/** Hooked as the app's classes load (plugins_loaded), before the platform judges a request. */
	public static function boot(): void {
		add_filter( 'zdz_privacy_view_allowed_ajax', array( __CLASS__, 'allowed_ajax' ) );
		add_filter( 'zdz_privacy_view_ajax_keys', array( __CLASS__, 'ajax_keys' ) );
		add_filter( 'zdz_privacy_view_allowed_apps', array( __CLASS__, 'allowed_apps' ) );
		add_filter( 'zdz_privacy_view_app_only', array( __CLASS__, 'allowed_apps' ) );
		add_filter( 'zdz_privacy_view_net_actions', array( __CLASS__, 'allowed_ajax' ) );
		add_filter( 'zdz_privacy_view_app_phrases', array( __CLASS__, 'app_phrases' ) );
		add_filter( 'zdz_privacy_view_allowed_rest', array( __CLASS__, 'allowed_rest' ), PHP_INT_MAX );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'guard' ), 1, 3 );
		foreach ( array_keys( self::FIELDS ) as $a ) {
			add_action( 'wp_ajax_' . $a, array( __CLASS__, 'handle' ) );   // no _nopriv: signed in only
		}
		add_action( 'admin_init', array( __CLASS__, 'guard_ajax' ), 0 );
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'settings_row' ) );
	}

	/** Forget what this request worked out (tests). */
	public static function flush(): void {
		self::$test = array();
	}

	/* ------------------------------------------------------------------ the switch and the lists */

	/** Is this account (default: the signed-in one) in Privacy View? */
	public static function is_on( $uid = null ): bool {
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'is_on' ) ) {
			return false;
		}
		return (bool) ZDZ_Privacy_View::is_on( null === $uid ? null : (int) $uid );
	}

	/** What an administrator opened. Anything unreadable is "off". */
	public static function mode(): string {
		$m = function_exists( 'get_option' ) ? get_option( self::MODE_OPTION, 'off' ) : 'off';
		return in_array( $m, self::MODES, true ) ? $m : 'off';
	}

	/** May the account make this request now? Exact names only. */
	public static function may( string $action ): bool {
		$mode = self::mode();
		return isset( self::FIELDS[ $action ] ) && ( 'book' === $mode || ( 'look' === $mode && in_array( $action, self::LOOKS, true ) ) );
	}

	/** The actions open now. */
	private static function open_actions(): array {
		return array_values( array_filter( array_keys( self::FIELDS ), array( __CLASS__, 'may' ) ) );
	}

	public static function allowed_ajax( $actions ) {
		return array_values( array_unique( array_merge( is_array( $actions ) ? $actions : array(), self::open_actions() ) ) );
	}

	public static function ajax_keys( $rows ) {
		$rows = is_array( $rows ) ? $rows : array();
		foreach ( self::open_actions() as $a ) {
			$rows[ $a ] = self::FIELDS[ $a ];
		}
		return $rows;
	}

	public static function allowed_apps( $apps ) {
		$apps = is_array( $apps ) ? $apps : array();
		if ( 'off' !== self::mode() && ! in_array( ZSCH_APP_ID, $apps, true ) ) {
			$apps[] = ZSCH_APP_ID;
		}
		return $apps;
	}

	/** No REST route of this app is open to the account, whatever was added. */
	public static function allowed_rest( $routes ) {
		return array_values( array_filter( is_array( $routes ) ? $routes : array(), static function ( $r ) {
			return ! self::our_route( (string) $r );
		} ) );
	}

	/** Whole phrases this app writes itself, so the platform does not take them for a name. */
	public static function app_phrases( $phrases ) {
		$phrases = is_array( $phrases ) ? $phrases : array();
		if ( 'off' === self::mode() ) {
			return $phrases;
		}
		$own = array( self::your_admin(), ZSCH_PV_Test::w_crew(), self::not_test(), self::not_crew() );
		foreach ( ZSCH_Visits::KINDS as $k ) {
			$own[] = ZSCH_Visits::label( $k );
			$own[] = ZSCH_Visits::book_label( $k );
		}
		foreach ( $own as $p ) {
			// The platform reads phrases of two words or more, in plain letters and a few marks, up to 60 characters.
			if ( strlen( $p ) <= 60 && preg_match( '/\A[A-Za-z][A-Za-z ,.\'&\/()\-]*\z/', $p ) && false !== strpos( trim( $p ), ' ' ) ) {
				$phrases[] = $p;
			}
		}
		return array_values( array_unique( $phrases ) );
	}

	private static function our_route( string $route ): bool {
		$base = '/' . trim( defined( 'ZDZ_REST_NS' ) ? (string) ZDZ_REST_NS : 'zorderz/v1', '/' ) . ZSCH_REST::ROUTE_BASE;
		$r    = '/' . trim( $route, '/' );
		return $r === $base || 0 === strpos( $r, $base . '/' );
	}

	/** The second wall: the account gets no route of this app, even if one were listed by mistake. */
	public static function guard( $result, $server = null, $request = null ) {
		if ( null !== $result || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $result;
		}
		if ( ! self::our_route( (string) $request->get_route() ) || ! self::is_on() ) {
			return $result;
		}
		return new WP_Error( 'zdz_privacy_view', self::not_here(), array( 'status' => 403 ) );
	}

	/** The same wall on admin-ajax.php: any request of this app that is not open to the account ends here. */
	public static function guard_ajax(): void {
		if ( ! wp_doing_ajax() || ! self::is_on() ) {
			return;
		}
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only to refuse the request, never to act on it
		if ( 0 === strpos( $action, 'zsch' ) && ! self::may( $action ) ) {
			wp_send_json_error( array( 'code' => 'zdz_privacy_view', 'message' => self::not_here() ), 403 );
		}
	}

	/* ------------------------------------------------------------------ words */

	private static function not_here(): string {
		return __( 'Not available in Privacy View.', 'zorderz' );
	}

	public static function not_test(): string {
		return __( 'In Privacy View, visits are booked only on test Projects.', 'zorderz' );
	}

	public static function not_crew(): string {
		return __( 'In Privacy View, a visit is only for you or your administrator.', 'zorderz' );
	}

	private static function hidden_words(): string {
		return __( 'Hidden in Privacy View', 'zorderz' );
	}

	private static function your_admin(): string {
		return __( 'Your administrator', 'zorderz' );
	}

	private static function refuse( string $why ): array {
		return array( 'success' => false, 'error' => $why );
	}

	/* ------------------------------------------------------------------ the six requests */

	/**
	 * One handler for the six. The same gates the REST routes keep: the account
	 * itself, its nonce, the switch, customer-facing mode, access to the Schedule
	 * (and the right to write, for all but the board), and the hourly limit the
	 * REST writes share.
	 */
	public static function handle(): void {
		$uid = get_current_user_id();
		if ( $uid <= 0 || ! self::is_on( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'This is for a Privacy View account only.', 'zorderz' ) ), 403 );
		}
		if ( ! check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Reload the page.', 'zorderz' ) ), 403 );
		}
		$action = self::field( 'action' );
		if ( ! self::may( $action ) || ! class_exists( 'ZSCH_Booking' ) ) {
			wp_send_json_error( array( 'message' => self::not_here() ), 403 );
		}
		if ( class_exists( 'ZSCH_Widget' ) && ! ZSCH_Widget::should_render() ) {
			wp_send_json_error( array( 'message' => __( 'Not available.', 'zorderz' ) ), 404 );
		}
		if ( ! zsch_user_has_access( $uid ) || ( 'zsch_pv_board' !== $action && ! zsch_user_can_write( $uid ) ) ) {
			wp_send_json_error( array( 'message' => __( 'Your account cannot use the Schedule.', 'zorderz' ) ), 403 );
		}
		if ( in_array( $action, self::WRITES, true ) ) {
			$wait = ZSCH_Booking::wait_for( $uid );
			if ( $wait > 0 ) {
				wp_send_json_error( array( 'message' => ZSCH_Booking::too_many( $wait ) ), 429 );
			}
		}
		// One shape for the page: what the REST route would answer, as the data of a successful reply.
		wp_send_json_success( self::code_view( $action, self::answer( $action, $uid ), $uid ) );
	}

	/** One request's answer, before it is coded. */
	private static function answer( string $action, int $uid ): array {
		switch ( $action ) {
			case 'zsch_pv_board':
				$days = (int) self::field( 'days' );
				return self::board( $uid, self::field( 'start' ), $days > 0 ? $days : 7 );
			case 'zsch_pv_options':
				return self::options( $uid, self::field( 'ns' ), self::field( 'ref' ), (int) self::field( 'appt' ) );
			case 'zsch_pv_days':
				$count = (int) self::field( 'count' );
				// The two its sheet offers, and nobody else's day.
				$who = array_values( array_intersect( self::ids( 'user_ids' ), self::allowed_people( $uid ) ) );
				return ZSCH_Booking::days( $uid, $who, self::field( 'from' ), $count > 0 ? $count : 10, (int) self::field( 'exclude' ) );
			case 'zsch_pv_book':
				return self::book( $uid, self::when() + array(
					'sheet'             => self::field( 'sheet' ),
					'note'              => self::field( 'note', true ),
					'client_request_id' => self::field( 'client_request_id' ),
					'shown'             => array( 'date' => self::field( 'shown_date' ), 'start' => self::field( 'shown_start' ), 'end' => self::field( 'shown_end' ) ),
				) );
			case 'zsch_pv_move':
				return self::move( $uid, (int) self::field( 'id' ), self::when() );
			case 'zsch_pv_cancel':
				return self::cancel( $uid, (int) self::field( 'id' ) );
		}
		return self::refuse( self::not_here() );
	}

	/** The day, the times and the people a booking or a move names. */
	private static function when(): array {
		return array(
			'date'  => self::field( 'date' ),
			'start' => self::field( 'start' ),
			'end'   => self::field( 'end' ),
			'crew'  => self::ids( 'crew' ),
		);
	}

	/** One text field of the request, cleaned; '' when it is missing or not text. */
	private static function field( string $name, bool $lines = false ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- every request comes through handle(), which checks the nonce before it answers
		if ( ! isset( $_POST[ $name ] ) || ! is_string( $_POST[ $name ] ) ) {
			return '';
		}
		return $lines ? sanitize_textarea_field( wp_unslash( $_POST[ $name ] ) ) : sanitize_text_field( wp_unslash( $_POST[ $name ] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/** @return int[] one list of ids of the request, sent as name[] or as "1,2". */
	private static function ids( string $name ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- every request comes through handle(), which checks the nonce before it answers
		$raw = isset( $_POST[ $name ] ) ? map_deep( wp_unslash( $_POST[ $name ] ), 'sanitize_text_field' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value goes through sanitize_text_field here and is read as a number below
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		return ZSCH_Booking::clean_ids( $raw );
	}

	/* ------------------------------------------------------------------ the rules */

	/** Who the account may book for: itself, and the one administrator it may message. @return int[] */
	public static function allowed_people( int $uid ): array {
		$admin = ZSCH_PV_Test::admin_id();
		return $admin > 0 && $admin !== $uid ? array( $uid, $admin ) : array( $uid );
	}

	/**
	 * Is this Project a test one, for this account? Jobs answers for the Projects
	 * it may open: marked as a test by an administrator, or a customer who carries
	 * the test mark. No answer is no.
	 */
	public static function project_is_test( $project_id, int $uid ): bool {
		$pid = ZSCH_Booking::clean_ref( $project_id );
		if ( '' === $pid || $uid <= 0 ) {
			return false;
		}
		$k = $pid . ':' . $uid;
		if ( ! isset( self::$test[ $k ] ) ) {
			$p                = apply_filters( 'zdz_notes_project', null, $pid, $uid );
			self::$test[ $k ] = is_array( $p ) && ( true === ( $p['marked_test'] ?? null )
				|| ( is_string( $p['customer'] ?? null ) && ZSCH_PV_Test::is_test_name( $p['customer'] ) ) );
		}
		return self::$test[ $k ];
	}

	/** Is this composed or kept bundle a test Project's? */
	private static function bundle_is_test( array $bundle, int $uid ): bool {
		return ZSCH_PV_Test::bundle_pv( $bundle ) > 0
			|| ( 'project' === ( $bundle['origin']['ns'] ?? '' ) && self::project_is_test( $bundle['origin']['ref_id'] ?? '', $uid ) );
	}

	/** Is this visit a test one: marked on its row and for this account, or on a test Project? */
	private static function visit_is_test( int $appt_id, int $uid ): bool {
		$row = $appt_id > 0 ? ZSCH_Appointments::get_raw( $appt_id ) : null;
		if ( ! is_array( $row ) ) {
			return false;
		}
		if ( ZSCH_PV_Test::of( $row ) > 0 ) {
			return ZSCH_PV_Test::sees( $uid, $row );
		}
		return self::project_is_test( ZSCH_Booking::project_for( $appt_id, $uid ), $uid );
	}

	/** The sheet's options, for a test Project only. */
	public static function options( int $uid, string $ns, string $ref, int $appt ): array {
		$ref = ZSCH_Booking::clean_ref( $ref );
		if ( 'project' !== $ns || '' === $ref ) {
			return self::refuse( self::not_test() );
		}
		if ( $appt > 0 ) {
			$of = ZSCH_Booking::project_for( $appt, $uid );
			if ( ! self::visit_is_test( $appt, $uid ) || ( '' !== $of && $of !== $ref ) ) {
				return self::refuse( self::not_test() );
			}
		} elseif ( ! self::project_is_test( $ref, $uid ) && ! self::bundle_is_test( Zsch_Intake::compose( $ns, $ref, $uid ), $uid ) ) {
			return self::refuse( self::not_test() );
		}
		$res = ZSCH_Booking::options( $uid, 'project', $ref, $appt );
		// Already booked: the visit it opened to move has to be a test one as well.
		$have = (int) ( $res['booked']['appt_id'] ?? 0 );
		return $have > 0 && ! self::visit_is_test( $have, $uid ) ? self::refuse( self::not_test() ) : $res;
	}

	/** Book: what the sheet was opened for must be a test Project. It is read, not spent, before the check. */
	public static function book( int $uid, array $in ): array {
		$held   = Zsch_Intake::peek( (string) ( $in['sheet'] ?? '' ), $uid );
		$bundle = (array) ( $held['sheet'] ?? array() );
		$rid    = (string) ( $in['client_request_id'] ?? '' );
		if ( ! $bundle ) {
			/* A press sent again after the first one spent the sheet: answered with the
			 * visit it made, which was checked then. Nothing new is written. */
			$res = ZSCH_Booking::book( $uid, array( 'token' => '', 'client_request_id' => $rid ) );
			return ! empty( $res['success'] ) && empty( $res['replayed'] ) ? self::refuse( self::not_test() ) : $res;
		}
		if ( ! self::bundle_is_test( $bundle, $uid ) ) {
			return self::refuse( self::not_test() );
		}
		if ( array() !== array_diff( (array) $in['crew'], self::allowed_people( $uid ) ) ) {
			return self::refuse( self::not_crew() );
		}
		$shown = $in['shown'] ?? array();
		return ZSCH_Booking::book( $uid, array(
			'token'             => (string) $in['sheet'],
			'date'              => $in['date'],
			'start'             => $in['start'],
			'end'               => $in['end'],
			'crew'              => $in['crew'],
			'note'              => (string) ( $in['note'] ?? '' ),
			'client_request_id' => $rid,
			'shown'             => '' !== (string) ( $shown['date'] ?? '' ) ? $shown : null,
		) );
	}

	public static function move( int $uid, int $id, array $in ): array {
		if ( ! self::visit_is_test( $id, $uid ) ) {
			return self::refuse( self::not_test() );
		}
		if ( array() !== array_diff( (array) $in['crew'], self::allowed_people( $uid ) ) ) {
			return self::refuse( self::not_crew() );
		}
		return ZSCH_Booking::move( $uid, $id, $in );
	}

	public static function cancel( int $uid, int $id ): array {
		return self::visit_is_test( $id, $uid ) ? ZSCH_Booking::cancel( $uid, $id ) : self::refuse( self::not_test() );
	}

	/** The board, with only test Projects in the work list and the suggested days. The rest is coded in code_view(). */
	public static function board( int $uid, string $start, int $days ): array {
		$res  = ZSCH_Booking::board( $uid, $start, $days );
		$keep = static function ( $row ) use ( $uid ) {
			return self::project_is_test( $row['project_id'] ?? '', $uid );
		};
		if ( is_array( $res['needs_day'] ) ) {
			$res['needs_day'] = array_values( array_filter( $res['needs_day'], $keep ) );
		}
		$res['hints']      = array_values( array_filter( $res['hints'], $keep ) );
		$res['can_book']   = $res['can_book'] && 'book' === self::mode();
		$res['can_search'] = false;   // the job search reads every Project's customer: the account books from a Project
		$res['pv']         = true;
		return $res;
	}

	/* ------------------------------------------------------------------ coding, where the data is */

	/** One person as the account sees them. */
	public static function person_label( int $person_id, int $uid ): array {
		if ( $person_id === $uid ) {
			return array( 'name' => __( 'You', 'zorderz' ), 'initials' => 'ME' );
		}
		if ( $person_id > 0 && $person_id === ZSCH_PV_Test::admin_id() ) {
			return array( 'name' => self::your_admin(), 'initials' => 'AD' );
		}
		$name = self::hidden_words();
		try {
			if ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'staff' ) ) {
				$name = (string) ZDZ_Privacy_View::staff( $person_id );
			}
		} catch ( \Throwable $e ) {
			$name = self::hidden_words();
		}
		return array( 'name' => $name, 'initials' => '··' );
	}

	/** The platform's prose pass. When it cannot run, or refuses the text, none of the words leave and the rest still answers. */
	private static function prose( string $s ): string {
		if ( '' === $s ) {
			return '';
		}
		try {
			if ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'mask_prose' ) ) {
				return (string) ZDZ_Privacy_View::mask_prose( $s );
			}
		} catch ( \Throwable $e ) {
			unset( $e );   // closed, below
		}
		return self::hidden_words();
	}

	private static function people( array $people, int $uid ): array {
		foreach ( $people as $i => $p ) {
			$l             = self::person_label( (int) ( $p['user_id'] ?? 0 ), $uid );
			$people[ $i ]  = array_merge( $p, $l );
			if ( isset( $p['color'] ) ) {
				$people[ $i ]['color'] = '';
			}
		}
		return $people;
	}

	/** Code one answer for the account. Reads only its input and the platform's coder. */
	public static function code_view( string $action, array $res, int $uid ): array {
		if ( empty( $res['success'] ) ) {
			return $res;
		}
		switch ( $action ) {
			case 'zsch_pv_options':
				$ok            = self::allowed_people( $uid );
				$res['people'] = self::people( array_values( array_filter( (array) $res['people'], static function ( $p ) use ( $ok ) {
					return in_array( (int) ( $p['user_id'] ?? 0 ), $ok, true );
				} ) ), $uid );
				$res['crew_default'] = array_values( array_intersect( array_map( 'intval', (array) $res['crew_default'] ), $ok ) );
				if ( is_array( $res['booked'] ?? null ) ) {
					$res['booked']['crew'] = array_values( array_intersect( array_map( 'intval', (array) $res['booked']['crew'] ), $ok ) );
				}
				if ( is_array( $res['hint'] ?? null ) ) {
					// Why a day is suggested may name an installer. The day and the times stay.
					$res['hint']['basis']            = '';
					$res['hint']['assignee_user_id'] = in_array( (int) $res['hint']['assignee_user_id'], $ok, true ) ? (int) $res['hint']['assignee_user_id'] : 0;
				}
				$res['place']['address'] = '';   // the sheet shows the street and the town
				return $res;

			case 'zsch_pv_book':
			case 'zsch_pv_move':
				$a          = (array) $res['appointment'];
				$a['title'] = '';
				$a['crew']  = self::people( (array) $a['crew'], $uid );
				$res['appointment'] = $a;
				$res['line']        = ZSCH_Booking::line( $a, array_column( $a['crew'], 'name' ), ! empty( $res['moved'] ) );
				return $res;

			case 'zsch_pv_board':
				$res['people'] = self::people( (array) $res['people'], $uid );
				foreach ( (array) $res['visits'] as $i => $v ) {
					$pid = (string) ( $v['project_id'] ?? '' );
					if ( ! empty( $v['test'] ) || self::project_is_test( $pid, $uid ) ) {
						$res['visits'][ $i ]['can_move'] = ! empty( $v['can_move'] ) && 'book' === self::mode();
						continue;   // a test Project's place is test data
					}
					// A linked visit is named by its Project's code alone; anything else is masked whole.
					$code                            = (string) ( $v['project_code'] ?? '' );
					$res['visits'][ $i ]['title']    = '' !== $pid && '' !== $code ? $code : self::prose( (string) ( $v['title'] ?? '' ) );
					$res['visits'][ $i ]['can_move'] = false;
				}
				return $res;
		}
		return $res;
	}

	/* ------------------------------------------------------------------ the switch on the settings page */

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
			<th scope="row"><?php esc_html_e( 'Schedule in Privacy View', 'zorderz' ); ?></th>
			<td>
				<select name="<?php echo esc_attr( self::MODE_OPTION ); ?>">
					<option value="off" <?php selected( 'off' === $mode ); ?>><?php esc_html_e( 'Off', 'zorderz' ); ?></option>
					<option value="look" <?php selected( 'look' === $mode ); ?>><?php esc_html_e( 'Look at the week', 'zorderz' ); ?></option>
					<option value="book" <?php selected( 'book' === $mode ); ?>><?php esc_html_e( 'Look, and book visits on test Projects', 'zorderz' ); ?></option>
				</select>
				<p class="description"><?php esc_html_e( 'Whether an account in Privacy View may open the Schedule: the week board, with people and customers shown as codes. With booking, it may book a visit for itself or its admin on a test Project, and nowhere else. To everyone else such a visit is busy time.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php
	}
}
