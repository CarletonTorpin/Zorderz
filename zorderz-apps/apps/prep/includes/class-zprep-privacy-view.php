<?php
/**
 * ZPREP_Privacy_View — Prep for an account in Privacy View (the platform's ZDZ_Privacy_View), and its test orders.
 *
 * Prep stays closed to such an account until an administrator opens it (Zorderz, Settings, "Prep in Privacy View": option
 * zprep_privacy_view_mode, off by default). Opened, THE ACCOUNT MAY
 *   read     the Approved to Cut list and the shop's own jobs, as cards. Each is built again here from a list of fields: a
 *            customer and a document number as codes, a team member as a code, no lead or customer id, no phone, no street;
 *            what somebody typed goes through the platform's prose pass. If the coder cannot run, the words are not sent.
 *            A customer's job does not open: its plan reads the customer's notes;
 *   make     an internal order that is ALWAYS A TEST: its purpose is the one kept for tests, its name begins with the
 *            business's test mark, it waits like an order the shop sends, and its notice rings only the administrator the
 *            account may message (admin_id()). At most MAX_PER_DAY a day;
 *   handle   ONLY its own test orders: plan one, mark it cut, take it back while it waits, remove it.
 * IT MAY NOT look anything up, read a photo, take, give or assign an order, see the people list or the settings, or change
 * anything that is not its own test order.
 *
 * A TEST ORDER NEVER REACHES THE SHOP. The two who see one are its maker and that administrator (sees()). Nobody else has it
 * in a list, a count or a notice, can open it, take it or be given it (may_take()). It is not on the year-end page, it is
 * numbered apart, it never uses the shop's leftover stock and its offcuts are never logged as leftovers.
 *
 * The app tells the platform about exactly ACTIONS and their fields; guard() refuses every other request of this app
 * itself, before any handler runs, in case that list is ever widened, and codes each reply on its way out. The platform's
 * own pass runs on top.
 *
 * @package Zorderz\Prep
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZPREP_Privacy_View {

	/** off | on: whether Prep is open to an account in Privacy View. */
	const MODE_OPTION = 'zprep_privacy_view_mode';

	/** The only requests of this app the account may make, each with the only fields it may carry. */
	const ACTIONS = array(
		'zprep_approved_to_cut'      => array(),
		'zprep_remakes_list'         => array(),
		'zprep_compute_cuts'         => array( 'measurements', 'use_leftovers', 'source_job', 'lead_id', 'customer_name', 'customer_id', 'card_ref', 'workspace', 'force_roll', 'debug' ),
		'zprep_internal_shop_create' => array( 'kind', 'customer_label', 'purpose_code', 'for_whom', 'reason_text', 'color', 'stock', 'force_roll', 'sheet_w', 'sheet_l', 'pieces' ),
		'zprep_internal_take_back'   => array( 'remake_id' ),
		'zprep_remake_set_status'    => array( 'remake_id', 'status' ),
		'zprep_remake_mark_cut'      => array( 'remake_id', 'undo' ),
	);

	/** Fields of a reply whose one-word value is this app's own word ("status": "open"), never anybody's. */
	const OWN_VALUE_KEYS = array( 'kind', 'status', 'shape', 'color', 'mode', 'source', 'state', 'class', 'work_class', 'purpose_code', 'purpose_label', 'reason_code', 'reason_label' );

	const MAX_PER_DAY = 20;

	private static $booted = false;
	/** @var array|null { action, uid }: the request whose reply is being coded. */
	private static $pending = null;
	/** @var string what a partial flush handed over before the end: held, never sent. */
	private static $held = '';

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
		add_action( 'admin_init', array( __CLASS__, 'guard' ), 0 ); // admin-ajax.php runs this before the request's own handler
		add_action( 'admin_init', array( __CLASS__, 'register_setting' ) );
		add_action( 'zdz_core_settings_rows', array( __CLASS__, 'settings_row' ) );
	}

	/* ================================================================
	 * THE SWITCH AND THE LISTS
	 * ================================================================ */

	/** Has an administrator opened Prep to accounts in Privacy View? Anything unreadable is no. */
	public static function open(): bool {
		return 'on' === get_option( self::MODE_OPTION, 'off' );
	}

	/**
	 * Is the signed-in person (or $uid) an account in Privacy View? When that cannot be asked, yes for whoever is being
	 * served, the stricter answer; never for somebody else, which would hide their orders as tests.
	 */
	public static function on( $uid = null ): bool {
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'is_on' ) ) {
			return false; // no such accounts here
		}
		try {
			return (bool) ( null === $uid ? ZDZ_Privacy_View::is_on() : ZDZ_Privacy_View::is_on( (int) $uid ) );
		} catch ( \Throwable $e ) {
			return null === $uid || (int) $uid === (int) get_current_user_id();
		}
	}

	/** The administrator the account may message; 0 when none is chosen or it cannot be asked. */
	public static function admin_id(): int {
		try {
			return class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'dm_partner' ) ? (int) ZDZ_Privacy_View::dm_partner() : 0;
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	public static function allowed_apps( $apps ) {
		$apps = is_array( $apps ) ? $apps : array();
		if ( self::open() && ! in_array( ZPREP_APP_ID, $apps, true ) ) {
			$apps[] = ZPREP_APP_ID;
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

	/** Every reply is read by the platform's second reader too; a card marked "mine" holds the account's own words. */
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
		if ( ! self::open() ) {
			return $phrases;
		}
		$own = array_merge(
			array( __( 'Ready to Cut', 'zorderz' ), __( 'Cut Sheets', 'zorderz' ), __( 'Internal order', 'zorderz' ), self::your_admin(), __( 'your administrator', 'zorderz' ), self::hidden(), ZPREP_Remakes::purpose_label( ZPREP_Settings::TEST_PURPOSE ) ),
			array_column( ZPREP_Remakes::purposes(), 'label' ),
			array_values( ZPREP_Remakes::reasons() ),
			array_values( ZPREP_Settings::internal_kinds() )
		);
		foreach ( $own as $p ) {
			// The platform takes phrases of two words or more, in plain letters and a few marks, up to 60 characters.
			if ( strlen( $p ) <= 60 && preg_match( '/\A[A-Za-z][A-Za-z ,.\'&\/()\-]*\z/', $p ) && false !== strpos( trim( $p ), ' ' ) ) {
				$phrases[] = $p;
			}
		}
		return array_values( array_unique( $phrases ) );
	}

	public static function register_setting(): void {
		register_setting( 'zdz_core_settings_group', self::MODE_OPTION, array(
			'type'              => 'string',
			'default'           => 'off',
			'sanitize_callback' => static function ( $v ): string { return 'on' === $v ? 'on' : 'off'; },
		) );
	}

	public static function settings_row(): void {
		?>
		<tr>
			<th scope="row"><label for="<?php echo esc_attr( self::MODE_OPTION ); ?>"><?php esc_html_e( 'Prep in Privacy View', 'zorderz' ); ?></label></th>
			<td>
				<select id="<?php echo esc_attr( self::MODE_OPTION ); ?>" name="<?php echo esc_attr( self::MODE_OPTION ); ?>">
					<option value="off" <?php selected( ! self::open() ); ?>><?php esc_html_e( 'Off', 'zorderz' ); ?></option>
					<option value="on" <?php selected( self::open() ); ?>><?php esc_html_e( 'On', 'zorderz' ); ?></option>
				</select>
				<p class="description"><?php esc_html_e( 'Whether an account in Privacy View may use Prep: the Approved to Cut list and the shop\'s own jobs, with customers, numbers and team members shown as codes. It can send, plan and remove only its own test orders. Those are seen by that account and the administrator it may message, by nobody else, and are counted nowhere.', 'zorderz' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/* ================================================================
	 * TEST ORDERS
	 * ================================================================ */

	/** Is $row the account's own test order? */
	public static function mine( ?array $row, int $uid ): bool {
		return $uid > 0 && ZPREP_Remakes::is_test( $row ) && $uid === (int) ( $row['created_by'] ?? 0 );
	}

	/** May $uid see something that is account $pv's test? The account itself, and its administrator. */
	public static function sees_account( int $pv, int $uid ): bool {
		return $uid > 0 && ( $uid === $pv || $uid === self::admin_id() );
	}

	/** May $uid see this shop job? A test order: its maker and the account's administrator only. Any other: this rule says nothing. */
	public static function sees( ?array $row, int $uid ): bool {
		return ! ZPREP_Remakes::is_test( $row ) || self::sees_account( (int) ( $row['created_by'] ?? 0 ), $uid );
	}

	/** The test order a job key names, or null. */
	private static function test_row( string $job_key ): ?array {
		$id  = ZPREP_Remakes::id_from_job_key( trim( $job_key ) );
		$row = $id > 0 ? ZPREP_Remakes::get( $id ) : null;
		return ZPREP_Remakes::is_test( $row ) ? $row : null;
	}

	/** Is this job a test order's? */
	public static function is_test_job( string $job_key ): bool {
		return null !== self::test_row( $job_key );
	}

	/** May this job be given to $uid? A test order only to the two who may see it. */
	public static function may_take( string $job_key, int $uid ): bool {
		return self::sees( self::test_row( $job_key ), $uid );
	}

	/** Why a test was not given to somebody. */
	public static function test_assign(): string {
		return __( 'A test job can be given only to the test account or its administrator.', 'zorderz' );
	}

	/** Count one more test order for $uid today; false once MAX_PER_DAY are made: each rings its administrator's bell. */
	public static function count_today( int $uid ): bool {
		$k = 'zprep_pv_orders_' . $uid . '_' . gmdate( 'Ymd' );
		$n = (int) get_transient( $k );
		if ( $n >= self::MAX_PER_DAY ) {
			return false;
		}
		set_transient( $k, $n + 1, DAY_IN_SECONDS );
		return true;
	}

	/** The words a test record begins with: the business's own mark. */
	public static function test_mark(): string {
		$mark = class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'test_mark' ) ? trim( (string) ZDZ_Privacy_View::test_mark() ) : trim( (string) get_option( 'zdz_test_mark', '' ) );
		return '' !== $mark ? $mark : 'Test Customer';
	}

	/** The name of an order the account makes: the test mark, then what was typed. */
	public static function test_name( string $typed ): string {
		$mark = self::test_mark();
		$rest = trim( (string) preg_replace( '/\A(?:\s*' . preg_quote( $mark, '/' ) . '(?![\p{L}\p{N}])[\s:.,\-]*)+/iu', '', trim( $typed ) ) );
		return $mark . ': ' . ( '' !== $rest ? $rest : __( 'test order', 'zorderz' ) );
	}

	/* ================================================================
	 * THE APP'S OWN LOCK
	 * ================================================================ */

	private static function refused(): string {
		return __( 'Not available in Privacy View.', 'zorderz' );
	}

	/**
	 * For the account, a request of this app that is not one of ACTIONS (or any at all while Prep is closed to it) ends here,
	 * and so does a write to anything but its own test order. What is let by is coded on its way out (code_output()).
	 */
	public static function guard(): void {
		$word = static function ( $v ): string { return is_string( $v ) ? (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $v ) ) : ''; };
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- read only to refuse the request, never to act on it; both are reduced to letters, digits, "_" and "-" by $word
		$action = $word( isset( $_REQUEST['action'] ) ? wp_unslash( $_REQUEST['action'] ) : '' );
		$page   = $word( isset( $_GET['page'] ) ? wp_unslash( $_GET['page'] ) : '' );
		// phpcs:enable
		if ( 0 !== strpos( $action, 'zprep' ) && 0 !== strpos( $page, 'zprep' ) || ! self::on() ) {
			return;
		}
		if ( ! ( ( defined( 'DOING_AJAX' ) && DOING_AJAX ) || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) ) ) {
			wp_die( esc_html( self::refused() ), '', array( 'response' => 403 ) ); // Prep's settings, the year-end page and its spreadsheet
			return;
		}
		if ( ! self::open() || ! isset( self::ACTIONS[ $action ] ) ) {
			wp_send_json_error( array( 'code' => 'zdz_privacy_view', 'message' => self::refused() ), 403 );
			return;
		}
		$uid = (int) get_current_user_id();
		$why = self::why_not( $action, $uid );
		if ( '' !== $why ) {
			wp_send_json_error( array( 'code' => 'zdz_privacy_view', 'message' => $why ), 403 );
			return;
		}
		if ( 'zprep_compute_cuts' === $action ) { // an order is planned from its own row; nothing beside it is read or kept
			$_POST['use_leftovers'] = '0';
			unset( $_POST['lead_id'], $_POST['customer_name'], $_POST['customer_id'], $_POST['card_ref'], $_POST['debug'] );
		}
		self::$pending = array( 'action' => $action, 'uid' => $uid );
		self::$held    = '';
		ob_start( array( __CLASS__, 'code_output' ) );
	}

	/** Why the account may not make this request now; '' when it may. */
	public static function why_not( string $action, int $uid ): string {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the lock in front of the handler, which checks the nonce itself; the values only pick which order is looked at
		$id  = isset( $_POST['remake_id'] ) ? (int) $_POST['remake_id'] : 0;
		$own = static function ( int $rid ) use ( $uid ): bool { return self::mine( $rid > 0 ? ZPREP_Remakes::get( $rid ) : null, $uid ); };
		switch ( $action ) {
			case 'zprep_remake_set_status':
				$removes = isset( $_POST['status'] ) && 'void' === $_POST['status'];
				return $removes && $own( $id ) ? '' : __( 'In Privacy View, only your own test orders can be changed.', 'zorderz' );
			case 'zprep_remake_mark_cut':
			case 'zprep_internal_take_back':
				return $own( $id ) ? '' : __( 'In Privacy View, only your own test orders can be changed.', 'zorderz' );
			case 'zprep_compute_cuts':
				$job = isset( $_POST['source_job'] ) ? sanitize_text_field( wp_unslash( $_POST['source_job'] ) ) : '';
				if ( ! preg_match( '/\Aremake:(\d+)\z/', $job, $m ) ) {
					return __( 'Customer jobs do not open in Privacy View.', 'zorderz' );
				}
				return $own( (int) $m[1] ) ? '' : __( 'In Privacy View, only your own test orders open.', 'zorderz' );
		}
		// phpcs:enable
		return '';
	}

	/* ================================================================
	 * CODING
	 * ================================================================ */

	/**
	 * The output callback: the reply coded for the account, or a refusal; never the reply as it was. A clean drops what was
	 * written and keeps the job; a partial flush is held, not sent; only the end of the request codes and sends, once.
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
		$closed        = (string) wp_json_encode( array( 'success' => false, 'data' => array( 'message' => self::refused() ) ) );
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

	/** One reply as the account is sent it. Only known fields leave, and each that could hold a person is coded. */
	public static function code_reply( string $action, $d, int $uid, bool $ok = true ): array {
		$d = is_array( $d ) ? $d : array();
		if ( ! $ok ) {
			$said = (string) ( $d['message'] ?? '' );
			return array( 'message' => '' !== $said ? self::prose( $said ) : self::refused() );
		}
		$card = is_array( $d['remake'] ?? null ) ? self::code_card( $d['remake'], $uid ) : null;
		switch ( $action ) {
			case 'zprep_approved_to_cut':
				$jobs = array();
				foreach ( (array) ( $d['jobs'] ?? array() ) as $j ) {
					if ( is_array( $j ) ) {
						$jobs[] = in_array( $j['kind'] ?? '', array( ZPREP_Remakes::KIND_INTERNAL, ZPREP_Remakes::KIND_REMAKE ), true ) ? self::code_card( $j, $uid ) : self::code_job( $j );
					}
				}
				return array( 'configured' => ! empty( $d['configured'] ), 'stage' => self::prose( (string) ( $d['stage'] ?? '' ) ), 'jobs' => $jobs, 'mode' => 'team', 'is_admin' => false, 'trace' => array() )
					+ array_map( 'intval', array_intersect_key( $d, array( 'shown' => 1, 'total' => 1 ) ) ); // two numbers: "25 of 41"
			case 'zprep_remakes_list':
				$cards = array();
				foreach ( (array) ( $d['remakes'] ?? array() ) as $c ) {
					if ( is_array( $c ) ) {
						$cards[] = self::code_card( $c, $uid );
					}
				}
				return array( 'remakes' => $cards, 'can_manage' => false, 'mode' => 'team' );
			case 'zprep_internal_shop_create':
				return array( 'remake' => $card, 'sent_to' => __( 'your administrator', 'zorderz' ) );
			case 'zprep_internal_take_back':
			case 'zprep_remake_set_status':
				return array( 'remake' => $card );
			case 'zprep_remake_mark_cut':
				return array(
					'remake'    => $card,
					'cut_state' => self::plan( is_array( $d['cut_state'] ?? null ) ? $d['cut_state'] : array() ),
					'changed'   => (int) ( $d['changed'] ?? 0 ),
					'complete'  => ! empty( $d['complete'] ),
					'nothing'   => ! empty( $d['nothing'] ),
					'refused'   => self::prose( (string) ( $d['refused'] ?? '' ) ),
				);
			case 'zprep_compute_cuts':
				return self::plan( $d ); // its own test order's
		}
		return array();
	}

	/** A customer's job on the Approved to Cut list: what its card draws, coded. It does not open. */
	public static function code_job( array $j ): array {
		$name   = trim( (string) ( $j['customer'] ?? '' ) );
		$number = trim( (string) ( $j['estimate_number'] ?? '' ) );
		$who    = '' !== $name ? self::code( 'customer', $name ) : '';
		$doc    = '' !== $number ? self::code( 'invoice' === ( $j['billing_source'] ?? '' ) ? 'invoice' : 'estimate', $number ) : '';
		$date   = (string) ( $j['date'] ?? '' );
		$pv     = is_array( $j['plan_preview'] ?? null ) ? $j['plan_preview'] : array();
		$area   = array();
		foreach ( is_array( $pv['area'] ?? null ) ? $pv['area'] : array() as $color => $sq ) {
			if ( in_array( (string) $color, ZPREP_Settings::roll_colors(), true ) ) {
				$area[ (string) $color ] = (float) $sq;
			}
		}
		return array(
			'lead_id'         => 0,
			'customer'        => $who,
			'estimate_number' => $doc,
			'description'     => trim( $doc . ' · ' . $who, ' ·' ),
			'city'            => self::prose( (string) ( $j['city'] ?? '' ) ),
			'date'            => preg_match( '/\A[0-9][0-9 .\/\-]{3,18}\z/', $date ) ? $date : '',
			'cut_count'       => (int) ( $j['cut_count'] ?? 0 ),
			'plan_preview'    => $area ? array( 'pieces' => (int) ( $pv['pieces'] ?? 0 ), 'area' => $area ) : null,
			'billing_only'      => ! empty( $j['billing_only'] ),
			'billing_possible'     => ! empty( $j['billing_possible'] ),
			'billing_note'         => self::prose( (string) ( $j['billing_note'] ?? '' ) ),
			'pv_locked'       => true,
		) + ( empty( $j['test'] ) ? array() : array( 'test' => true ) );
	}

	/** A shop job's card (ZPREP_Remakes::card()) as the account sees it. */
	public static function code_card( array $c, int $uid ): array {
		$id    = (int) ( $c['remake_id'] ?? 0 );
		$row   = $id > 0 ? ZPREP_Remakes::get( $id ) : null;
		$mine  = self::mine( $row, $uid );
		$inner = ZPREP_Remakes::KIND_INTERNAL === ( $c['kind'] ?? '' );
		$title = (string) ( $c['title'] ?? '' );
		// A remake's title is its customer's name, and so is an order's for a customer. Those names are coded wherever they stand.
		$named = ! $inner || ZPREP_Remakes::purpose_is_customers( (string) ( $c['purpose_code'] ?? '' ) );
		$names = array_filter( array( $named ? trim( $title ) : '', trim( (string) ( $c['parent_label'] ?? '' ) ) ), 'strlen' );
		$words = static function ( $s ) use ( $mine, $names ): string { return $mine ? (string) $s : self::prose( self::without( (string) $s, $names ) ); };
		$kinds = ZPREP_Settings::internal_kinds();
		$rows  = array();
		foreach ( (array) ( $c['measurements'] ?? array() ) as $m ) {
			if ( ! is_array( $m ) ) {
				continue;
			}
			$one = array(
				'kind'      => isset( $kinds[ $m['kind'] ?? '' ] ) ? (string) $m['kind'] : 'custom',
				'qty'       => (int) ( $m['qty'] ?? 0 ),
				'width_in'  => isset( $m['width_in'] ) ? (float) $m['width_in'] : null,
				'height_in' => isset( $m['height_in'] ) ? (float) $m['height_in'] : null,
				'shape'     => 'rectangle' === ( $m['shape'] ?? '' ) ? 'rectangle' : 'circle',
				'color'     => self::color( $m['color'] ?? '' ),
				'notes'     => $words( $m['notes'] ?? '' ),
			);
			if ( ! empty( $m['as_cut'] ) ) {
				$one += array( 'as_cut' => true, 'cut_w_in' => (float) ( $m['cut_w_in'] ?? 0 ), 'cut_h_in' => (float) ( $m['cut_h_in'] ?? 0 ) );
			}
			$rows[] = $one;
		}
		$by  = (int) ( $row['created_by'] ?? 0 );
		$to  = (int) ( $c['assignee_id'] ?? 0 );
		$day = (string) ( $c['install_date'] ?? '' );
		$out = array(
			'kind'           => $inner ? ZPREP_Remakes::KIND_INTERNAL : ZPREP_Remakes::KIND_REMAKE,
			'remake_id'      => $id,
			'job_key'        => ZPREP_Remakes::job_key( $id ),
			'source_job'     => ZPREP_Remakes::job_key( $id ),
			'title'          => $mine ? $title : ( $named && '' !== trim( $title ) ? self::code( 'customer', $title ) : $words( $title ) ),
			'parent_label'   => '' !== trim( (string) ( $c['parent_label'] ?? '' ) ) ? self::code( 'customer', (string) $c['parent_label'] ) : '',
			'parent_job_key' => '',
			'reason_code'    => (string) ( $c['reason_code'] ?? '' ),
			'reason_label'   => (string) ( $c['reason_label'] ?? '' ),
			'reason_text'    => $words( $c['reason_text'] ?? '' ),
			'standard_note'  => $words( $c['standard_note'] ?? '' ),
			'color'          => self::color( $c['color'] ?? '' ),
			'force_roll'     => (int) ( $c['force_roll'] ?? 0 ),
			'install_date'   => preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $day ) ? $day : '',
			'status'         => (string) ( $c['status'] ?? '' ),
			'assignee_id'    => 0,
			'assignee_name'  => $to > 0 ? self::person( $to, $uid ) : '',
			'measurements'   => $rows,
			'pinned'         => ! empty( $c['pinned'] ),
			'mine'           => $mine,
		);
		if ( ! $inner ) {
			return $out;
		}
		$sheet = is_array( $c['sheet'] ?? null ) ? $c['sheet'] : null;
		return $out + array(
			'ref_code'          => (string) ( $c['ref_code'] ?? '' ),
			'purpose_code'      => (string) ( $c['purpose_code'] ?? '' ),
			'purpose_label'     => (string) ( $c['purpose_label'] ?? '' ),
			'for_whom'          => $words( $c['for_whom'] ?? '' ),
			'sheet'             => $sheet ? array( 'w' => (float) ( $sheet['w'] ?? 0 ), 'l' => (float) ( $sheet['l'] ?? 0 ) ) : null,
			'sheets_used'       => (int) ( $c['sheets_used'] ?? 0 ),
			'pieces'            => (int) ( $c['pieces'] ?? 0 ),
			'pieces_cut_before' => (int) ( $c['pieces_cut_before'] ?? 0 ),
			'sq_in'             => (float) ( $c['sq_in'] ?? 0 ),
			'source'            => ZPREP_Remakes::SOURCE_PHOTO === ( $c['source'] ?? '' ) ? ZPREP_Remakes::SOURCE_PHOTO : '',
			'counted'           => ! empty( $c['counted'] ),
			'asked'             => ! empty( $c['asked'] ),
			'sent_by_name'      => empty( $c['asked'] ) ? '' : self::person( $by, $uid ),
			'sent_to_name'      => empty( $c['asked'] ) ? '' : ( $mine ? __( 'your administrator', 'zorderz' ) : self::person( ZPREP_Photo_Order::router_id(), $uid ) ), // it stands inside a sentence
			'labor_hours'       => (float) ( $c['labor_hours'] ?? 0 ),
			'labor_set'         => ! empty( $c['labor_set'] ),
			'labor_by_name'     => '' === (string) ( $c['labor_by_name'] ?? '' ) ? '' : __( 'Staff', 'zorderz' ),
		);
	}

	/** A plan or a cut state of the account's own test order: whoever cut it goes, and so does everything about people or leftovers. */
	private static function plan( array $d ): array {
		$gone = array( 'cut_by', 'cut_by_all', 'cut_by_name', 'cut_by_names', 'lead_id', 'customer_id', 'customer_name', 'debug', 'trace', 'leftover_reservations', 'user_id', 'actor' );
		$walk = static function ( array $a ) use ( &$walk, $gone ): array {
			$out = array();
			foreach ( $a as $k => $v ) {
				if ( is_string( $k ) && in_array( $k, $gone, true ) ) {
					continue;
				}
				$out[ $k ] = is_array( $v ) ? $walk( $v ) : $v;
			}
			return $out;
		};
		return $walk( $d );
	}

	private static function color( $c ): string {
		$c = strtolower( trim( (string) $c ) );
		return in_array( $c, ZPREP_Settings::roll_colors(), true ) ? $c : '';
	}

	/**
	 * Each of $names coded wherever it stands in $s, whatever its case; the e-mail addresses and links in $s whole before
	 * them (a name coded inside one would leave the rest of it readable).
	 */
	private static function without( string $s, array $names ): string {
		if ( '' === trim( $s ) ) {
			return $s;
		}
		try {
			$s = (string) ZDZ_Privacy_View::whole_addresses( $s );
		} catch ( \Throwable $e ) {
			return self::hidden(); // words that cannot be read are not sent
		}
		usort( $names, static function ( $a, $b ) { return strlen( $b ) <=> strlen( $a ); } ); // the longest first
		foreach ( $names as $name ) {
			$code = self::code( 'customer', $name );
			$next = preg_replace_callback( '/(?<![\p{L}\p{N}])' . preg_replace( '/\s+/', '\\s+', preg_quote( $name, '/' ) ) . '(?![\p{L}\p{N}])/iu', static function () use ( $code ) { return $code; }, $s );
			if ( null === $next ) {
				return self::hidden(); // words the pattern cannot read are not sent
			}
			$s = $next;
		}
		return $s;
	}

	private static function your_admin(): string {
		return __( 'Your administrator', 'zorderz' );
	}

	/** In place of words that could not be coded. */
	private static function hidden(): string {
		return __( 'Hidden in Privacy View', 'zorderz' );
	}

	/** A team member as the account knows them: itself, its administrator, or a code. */
	private static function person( int $who, int $uid ): string {
		if ( $who > 0 && $who === $uid ) {
			return __( 'You', 'zorderz' );
		}
		if ( $who > 0 && $who === self::admin_id() ) {
			return self::your_admin();
		}
		try {
			return $who > 0 ? (string) ZDZ_Privacy_View::staff( $who ) : __( 'Staff', 'zorderz' );
		} catch ( \Throwable $e ) {
			return __( 'Staff', 'zorderz' );
		}
	}

	/** Words through the platform's prose pass; when it cannot run, nothing of them is sent. */
	private static function prose( string $s ): string {
		if ( '' === trim( $s ) ) {
			return $s;
		}
		try {
			return (string) ZDZ_Privacy_View::mask_prose( $s );
		} catch ( \Throwable $e ) {
			return self::hidden();
		}
	}

	/** A customer ('customer') or a document's number ('estimate', 'invoice') as its code; a word that names nobody when it cannot be made. */
	private static function code( string $what, string $v ): string {
		try {
			return (string) ( 'customer' === $what ? ZDZ_Privacy_View::customer( $v ) : ZDZ_Privacy_View::doc( $what, $v ) );
		} catch ( \Throwable $e ) {
			return 'customer' === $what ? __( 'Customer', 'zorderz' ) : __( 'Document', 'zorderz' );
		}
	}
}
