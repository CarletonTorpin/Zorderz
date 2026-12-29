<?php
/**
 * ZEST_Desk - the Document desk: estimates, invoices and payments the team makes, sends and tracks on the business's
 * own document store, with or without a billing system connected.
 *
 *   the store      the documents gateway (ZEST_Docs_Gate). Every customer detail is locked here before it leaves.
 *   the numbers    the desk's own (DESK-E-0105-R4HW), a shape no billing system hands out. With a billing system that can
 *                  take the documents they are temporary; without one they are the numbers.
 *   who a document is for   every document names its salesperson (body `for`); an administrator may choose another.
 *   the customer   gets one email per press with one link in it, to this site's own page for the document
 *                  (ZEST_Desk_View): view and approve an estimate, see what an invoice still owes, take a PDF.
 *   the billing system   is never talked to here. ZEST_Desk_Catchup sends the documents on, once an administrator
 *                  switched it on; without it nothing about a billing system is offered.
 *
 * Off until an administrator turns it on under Zorderz -> Settings ("Document desk"), and then only once the gateway
 * answered a signed request. Off means off: no tile, and every action here refuses.
 *
 * Who sees what (never the shared device, never an account in Privacy View):
 *   everyone on the desk     what they made, and what is for them
 *   all documents            administrators, owners and the office, with "see other people's data"; and any other role the
 *                            business names (option zest_desk_see_all_roles)
 *   a document made from an estimate of the billing system   whoever may see that estimate, its maker's choice of
 *                            salesperson, and the owner, administrators and the office: never "sees all" alone
 *   voiding someone else's document or payment, turning its link off, everything on Admin   administrators
 *
 * The class is in parts, one trait each: ZEST_Desk_People (who), ZEST_Desk_Customer (the customer and the look-up),
 * ZEST_Desk_Reading (one document as the screens read it, the lists), ZEST_Desk_Writing (save, prefill, prices),
 * ZEST_Desk_Paper_Out (the paper, the email, the balance), ZEST_Desk_Sending (email, payments, voids, links, PDF),
 * ZEST_Desk_Earlier (documents that began in the billing system), ZEST_Desk_Admin (the administrators' panel). The sealed history
 * of the billing system is a class of its own (ZEST_History_Copy), with its own switch.
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zest-docs-gate.php';
require_once __DIR__ . '/class-zest-desk-words.php';
require_once __DIR__ . '/trait-zest-desk-people.php';
require_once __DIR__ . '/trait-zest-desk-customer.php';
require_once __DIR__ . '/trait-zest-desk-reading.php';
require_once __DIR__ . '/trait-zest-desk-writing.php';
require_once __DIR__ . '/trait-zest-desk-paper-out.php';
require_once __DIR__ . '/trait-zest-desk-sending.php';
require_once __DIR__ . '/trait-zest-desk-earlier.php';
require_once __DIR__ . '/trait-zest-desk-admin.php';
require_once __DIR__ . '/trait-zest-desk-estimates.php';
require_once __DIR__ . '/class-zest-desk-settings.php';
require_once __DIR__ . '/class-zest-desk-pack.php';

class ZEST_Desk {

	use ZEST_Desk_People, ZEST_Desk_Customer, ZEST_Desk_Reading, ZEST_Desk_Writing, ZEST_Desk_Paper_Out, ZEST_Desk_Sending, ZEST_Desk_Earlier, ZEST_Desk_Admin, ZEST_Desk_Estimates;

	const APP_ID = 'document-desk';
	const NONCE  = 'zest_desk';

	/** The switch ('off' | 'on', default 'off') and the first time it was turned on (ISO, UTC). */
	const MODE  = 'zest_desk_mode';
	const SINCE = 'zest_desk_since';

	/** The team roles whose people get the desk (filter zest_desk_roles may only take some off). */
	const ROLES = array( 'administrator', 'zdz_owner', 'zdz_admin', 'zdz_sales', 'zdz_operator', 'zdz_mfg', 'zdz_tech' );
	/** Roles that see every document besides the default tier: role slugs, the business's own choice. */
	const SEE_ALL_ROLES = 'zest_desk_see_all_roles';

	/** A document's limits: lines, a line's price, the total (minor units; money_max() has them in the business's currency), and the notes a person types. */
	const MAX_LINES       = 60;
	const MAX_RATE_CENTS  = 10000000;
	const MAX_TOTAL_CENTS = 100000000;
	/** The most the documents gateway keeps for one document or payment. */
	const GATE_MAX_CENTS  = 1000000000000;
	const NOTES_MAX       = 5000;

	/**
	 * What an administrator may change of the desk's limits (option zest_desk_limits): name => [ the usual number, the highest ].
	 * The highest are fixed: they are what a stolen account could send, and what a PDF and the store can hold.
	 */
	const LIMITS_OPT = 'zest_desk_limits';
	const LIMITS     = array( 'emails_hour' => array( self::MAILS_HOUR, 200 ), 'emails_day' => array( self::MAILS_DAY, 1000 ), 'lines' => array( self::MAX_LINES, 200 ) );

	/** Emails one person may send from the desk in a clock hour and in a day (UTC), until the business says; administrators are not limited. */
	const MAILS_HOUR = 15;
	const MAILS_DAY  = 60;
	/** Two emails of one document are at least this many seconds apart; a press holds the document this long at most. */
	const MAIL_GAP_S  = 60;
	const MAIL_LOCK_S = 180;

	/** Customer look-ups one person may make in a minute, and the matches one answers (a name list is not for harvesting). */
	const CLIENTS_PER_MIN = 60;
	const CLIENTS_MAX     = 6;
	/** How long a customer the look-up showed counts as offered to that person (and where that is kept). */
	const OFFERED   = 'zest_desk_offered_';
	const OFFERED_S = 43200;

	/** Items the price answer holds at most. */
	const PRICES_MAX = 3000;
	/** Where the fill-in words served from the price list are kept ("[color]": words only), and how many. */
	const FILL_INS_SEEN = 'zest_desk_fill_ins';
	const FILL_INS_MAX  = 300;

	/** Store pages (of 200) one look reads for someone who sees only their own, and the rows one list answers. */
	const LIST_SCAN_PAGES = 10;
	const LIST_ROWS       = 50;

	/** Admin, "What will be sent": documents shown (the store's own limit), seconds of work, seconds left of the request. */
	const PREVIEW_MAX    = 20;
	const PREVIEW_WORK_S = 20;
	const PREVIEW_LEFT_S = 10;
	/** Admin, "Check by hand": documents opened for their salesperson, in how long, each read, and not in an old request. */
	const CHECK_OPEN_MAX = 20;
	const CHECK_OPEN_S   = 8;
	const CHECK_READ_S   = 3;
	const CHECK_REQ_S    = 40;

	/** 'on' | 'off' (default): an invoice still owing is marked sent in the billing system, its reminders off. */
	const OWING_SENT = 'zest_desk_owing_sent';
	/** Who a document is for, chosen by an administrator: document id => user id (the newest last, at most this many). */
	const FOR_OVERRIDE     = 'zest_desk_for_override';
	const FOR_OVERRIDE_MAX = 500;

	/** The ways a payment can be recorded, and what the paper says under "How to pay" (both the business's own). */
	const PAY_METHODS     = 'zest_desk_pay_methods';
	const PAY_METHODS_MAX = 12;
	const HOW_TO_PAY      = 'zest_desk_how_to_pay';
	const HOW_TO_PAY_MAX  = 6;

	/** The terms of a document whose terms were left empty. */
	const DEFAULT_TERMS = 'zest_default_terms';

	/** The address each re-sent document last went to: desk id => sealed { to } (at most this many, the oldest go). */
	const OLD_SENT_TO     = 'zest_desk_old_sent_to_s';
	const OLD_SENT_TO_MAX = 500;

	/** How old this site's copy of the billing system may be and still be a customer's balance; and how far "ahead". */
	const FB_MAX_AGE_S = 10800;
	const FB_AHEAD_S   = 300;

	/** The email's button, and the customer page's: solid, in plain rgb(), a small radius (an email reads no theme colours). */
	const BUTTON_STYLE = 'display:inline-block;background:rgb(21,128,61);color:rgb(255,255,255);font:bold 16px/20px Arial,Helvetica,sans-serif;text-decoration:none;padding:14px 24px;border-radius:6px;border:0;';

	/** The customer's fields, in the order the body and the screens keep them, with each one's longest value. */
	const CUSTOMER_FIELDS = array(
		'name' => 200, 'first' => 100, 'last' => 200, 'company' => 200, 'email' => 200,
		'phone' => 50, 'phone_home' => 50, 'phone_work' => 50, 'fax' => 50,
		'street' => 200, 'street2' => 200, 'city' => 100, 'state' => 50, 'zip' => 20, 'country' => 60,
		'ship_street' => 200, 'ship_street2' => 200, 'ship_city' => 100, 'ship_state' => 50, 'ship_zip' => 20, 'ship_country' => 60,
		'tax_no' => 60, 'note' => 1000,
	);
	/** The fields that take no joiner characters (U+200C, U+200D): the email, the phones, the fax, the postal codes. */
	const NO_JOINERS = array( 'email', 'phone', 'phone_home', 'phone_work', 'fax', 'zip', 'ship_zip' );

	/**
	 * Characters taken out of what is typed: every control and format character but the joiners that letters and emoji need
	 * (U+200C, U+200D) and the tag characters of a flag (U+E0020-E007F, tags_in_flags_only()).
	 */
	const INVISIBLE = '(?:(?![\x{200C}\x{200D}\x{E0020}-\x{E007F}])[\p{Cc}\p{Cf}])';

	/** "No cut" for row_lines( $items, true ): the whole text, for comparing. */
	const WHOLE = 1000000;

	/** The desk's document id. */
	const ID_RE = '/^d_[a-z2-7]{20}\z/';

	/** Every action of the desk, and what answers it. */
	const ACTIONS = array(
		'zest_desk_boot'               => 'ajax_boot',
		'zest_desk_list'               => 'ajax_list',
		'zest_desk_get'                => 'ajax_get',
		'zest_desk_save'               => 'ajax_save',
		'zest_desk_prefill'            => 'ajax_prefill',
		'zest_desk_clients'            => 'ajax_clients',
		'zest_desk_prices'             => 'ajax_prices',
		'zest_desk_dep_fix'            => 'ajax_dep_fix',
		'zest_desk_tax'                => 'ajax_tax',
		'zest_desk_email'              => 'ajax_email',
		'zest_desk_pay'                => 'ajax_pay',
		'zest_desk_void'               => 'ajax_void',
		'zest_desk_pay_void'           => 'ajax_pay_void',
		'zest_desk_link_off'           => 'ajax_link_off',
		'zest_desk_pdf'                => 'ajax_pdf',
		'zest_desk_old_list'           => 'ajax_old_list',
		'zest_desk_old_get'            => 'ajax_old_get',
		'zest_desk_old_link'           => 'ajax_old_link',
		'zest_desk_admin'              => 'ajax_admin',
		'zest_desk_admin_set'          => 'ajax_admin_set',
		'zest_desk_admin_retry'        => 'ajax_admin_retry',
		'zest_desk_admin_done'         => 'ajax_admin_done',
		'zest_desk_admin_accept_retry' => 'ajax_admin_accept_retry',
		'zest_desk_admin_run'          => 'ajax_admin_run',
		'zest_desk_admin_preview'      => 'ajax_admin_preview',
		'zest_desk_admin_send_one'     => 'ajax_admin_send_one',
		'zest_desk_admin_set_for'      => 'ajax_admin_set_for',
		'zest_desk_history_get'        => 'ajax_history_get',
	);

	/** The desk's other parts, loaded when their file is there: [ class, file ]. */
	const PARTS = array(
		array( 'ZEST_Desk_Paper', 'class-zest-desk-paper.php' ),
		array( 'ZEST_Desk_Pdf', 'class-zest-desk-pdf.php' ),
		array( 'ZEST_Desk_Old', 'class-zest-desk-old.php' ),
		array( 'ZEST_Desk_View', 'class-zest-desk-view.php' ),
		array( 'ZEST_Desk_Catchup', 'class-zest-desk-catchup.php' ),
		array( 'ZEST_History_Copy', 'class-zest-history-copy.php' ),
		array( 'ZEST_Desk_Lead', 'class-zest-desk-lead.php' ),
		array( 'ZEST_Desk_Screen_Words', 'class-zest-desk-screen-words.php' ),
	);

	/** Tests: a callable( $to, $subject, $html, $headers ) used in place of wp_mail(). */
	public static $mailer = null;
	/** Tests: a callable answering the time in seconds, in place of microtime( true ), for the administrators' panel. */
	public static $clock = null;
	/** Tests: seconds of max_execution_time, in place of the PHP setting (0: none). */
	public static $exec_limit = null;
	/** Tests: are the desk's own parts here? null: look for them. */
	public static $screens = null;
	/** Tests: an object with nonce( string $action ): bool and reply( bool $ok, array $data, int $status ), in place of WordPress' own. */
	public static $request = null;

	/** Said before a refusal when a PDF was asked for and it is email's own refusal; '' otherwise. */
	private static $fail_lead = '';
	/** A text could not be checked for gate codes in this request: then no email and no PDF is made. */
	private static $unchecked = false;

	/* ------------------------------------------------------------------ boot */

	/** The desk's other parts, where their files are there: in the app each is read when it is first used. */
	public static function load(): void {
		foreach ( self::PARTS as $p ) {
			if ( class_exists( $p[0], false ) || ! is_readable( __DIR__ . '/' . $p[1] ) ) {
				continue;
			}
			if ( function_exists( 'zdz_app_file' ) ) {
				zdz_app_file( __DIR__ . '/' . $p[1] );
			} else {
				require_once __DIR__ . '/' . $p[1];
			}
		}
	}

	public static function init(): void {
		self::load();
		add_filter( 'zdz_core_credentials_services', array( 'ZEST_Docs_Gate', 'credentials_service' ) );
		add_filter( 'zdz_export_secret_option_names', array( 'ZEST_Docs_Gate', 'export_secret_names' ) );
		add_filter( 'zdz_salt_watch_breaks', array( 'ZEST_Docs_Gate', 'salt_watch' ), 10, 2 );
		add_filter( 'zdz_identity_pack_consumers', array( 'ZEST_Desk_Pack', 'register' ) );
		ZEST_Desk_Settings::init();
		add_filter( 'zdz_extra_allowed_apps', array( __CLASS__, 'grant' ), 10, 2 );
		add_action( 'after_setup_theme', array( __CLASS__, 'register_app' ), 20 );
		foreach ( self::ACTIONS as $action => $method ) {
			add_action( 'wp_ajax_' . $action, array( __CLASS__, $method ) );
		}
		if ( ! self::links_live() ) {
			return;   // never switched on: no customer page, no background work
		}
		if ( class_exists( 'ZEST_Desk_View' ) ) {
			ZEST_Desk_View::boot();
		}
		if ( class_exists( 'ZEST_Desk_Lead' ) ) {
			ZEST_Desk_Lead::init();
		}
		if ( class_exists( 'ZEST_Desk_Catchup' ) ) {
			add_action( 'init', static function () {   // before WordPress runs its own jobs (init, 10)
				ZEST_Desk_Catchup::init();
			}, 5 );
		}
		if ( class_exists( 'ZEST_History_Copy' ) ) {
			ZEST_History_Copy::init();
		}
	}

	/** Are the desk's own parts here: its script, its paper (which checks what may be sent), its PDF, its customer page? */
	private static function screens(): bool {
		return null !== self::$screens ? (bool) self::$screens
			: is_readable( dirname( __DIR__ ) . '/assets/js/desk.js' ) && class_exists( 'ZEST_Desk_Paper' ) && class_exists( 'ZEST_Desk_Pdf' ) && class_exists( 'ZEST_Desk_View' );
	}

	/** Can it be turned on: the gateway's settings are complete and every part is there. */
	public static function ready(): bool {
		return ZEST_Docs_Gate::configured() && self::screens();
	}

	/**
	 * The highest price of one line ('line') or the highest total and payment ('total') the desk takes, in hundredths: 100,000
	 * and 1,000,000 dollars, and what that is, to a power of ten, in a currency of smaller units. Filter:
	 * zest_desk_money_ceiling ( $cents, $which ); never above what the documents gateway keeps.
	 */
	public static function money_max( string $which ): int {
		$scale = class_exists( 'ZDZ_Business_Profile' ) && method_exists( 'ZDZ_Business_Profile', 'money_scale' ) ? (int) ZDZ_Business_Profile::money_scale() : 1;
		$max   = ( 'line' === $which ? self::MAX_RATE_CENTS : self::MAX_TOTAL_CENTS ) * $scale;
		return max( 100, min( self::GATE_MAX_CENTS, (int) apply_filters( 'zest_desk_money_ceiling', $max, $which ) ) );
	}

	/** One of the limits as typed or as a pack gives it: a whole number from 1 to its highest, else null. */
	public static function clean_limit( string $which, $v ): ?int {
		$v = is_scalar( $v ) && ! is_bool( $v ) ? trim( (string) $v ) : '';
		return isset( self::LIMITS[ $which ] ) && 1 === preg_match( '/^\d{1,4}\z/', $v ) && (int) $v >= 1 && (int) $v <= self::LIMITS[ $which ][1] ? (int) $v : null;
	}

	/** One of the desk's limits (LIMITS): the business's number, else the usual one. */
	public static function limit( string $which ): int {
		$own = get_option( self::LIMITS_OPT, array() );
		return self::clean_limit( $which, is_array( $own ) ? ( $own[ $which ] ?? '' ) : '' ) ?? self::LIMITS[ $which ][0];
	}

	/** Is the desk on: switched on, set up, and complete? */
	public static function on(): bool {
		return 'on' === get_option( self::MODE, 'off' ) && self::ready();
	}

	/**
	 * Has the desk ever been on? Then the pages its customers were sent a link to are served, and what waits for the billing
	 * system goes on, also while the desk is switched off for the team.
	 */
	public static function links_live(): bool {
		return '' !== (string) get_option( self::SINCE, '' );
	}

	/** The switch itself. On: only when it is ready (the settings screen has asked the gateway first). Answers what it is now. */
	public static function set_mode( bool $on ): bool {
		$on = $on && self::ready();
		update_option( self::MODE, $on ? 'on' : 'off', true );
		if ( $on && ! self::links_live() ) {
			update_option( self::SINCE, gmdate( 'Y-m-d\TH:i:s\Z' ), true );
		}
		return $on;
	}

	/** Deactivation: the background work of the desk's parts stops (the switches and the documents stay). */
	public static function unschedule(): void {
		foreach ( array( 'ZEST_Desk_Catchup::HOOK', 'ZEST_Desk_Catchup::OLD_ACCEPT_HOOK', 'ZEST_Desk_Catchup::OLD_BACKFILL', 'ZEST_Desk_Lead::HOOK', 'ZEST_Desk_Lead::BACKSTOP', 'ZEST_History_Copy::HOOK' ) as $c ) {
			if ( ! class_exists( explode( '::', $c )[0], false ) || ! defined( $c ) ) {
				continue;
			}
			$hook = (string) constant( $c );
			if ( function_exists( 'wp_unschedule_hook' ) ) {
				wp_unschedule_hook( $hook );   // every event of the hook, whatever its arguments
			} else {
				wp_clear_scheduled_hook( $hook );
			}
		}
	}

	/** Forgets what this request read (the tests: a new request). */
	public static function flush(): void {
		self::$overrides_read = null;
		self::$names          = array();
		self::$coded          = null;
		self::$fail_lead      = '';
		self::$unchecked      = false;
	}

	/* ------------------------------------------------------------------ the tile */

	/** Registers the tile with the theme (after_setup_theme), only while the desk is on. */
	public static function register_app(): void {
		if ( ! self::on() || ! interface_exists( '\Zorderz\Widget_App_Interface' ) || class_exists( 'ZEST_Desk_App', false ) ) {
			return;
		}
		require_once __DIR__ . '/class-zest-desk-app.php';
		add_filter( 'zdz_register_apps', static function ( $apps ) {
			$apps[ ZEST_Desk::APP_ID ] = new ZEST_Desk_App();
			return $apps;
		} );
	}

	/** What the page is given before it asks anything (window.zestDesk); everything else comes from zest_desk_boot. */
	public static function page_data( int $user_id ): array {
		return array(
			'ajaxurl' => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( self::NONCE ),
			'version' => defined( 'ZEST_VERSION' ) ? ZEST_VERSION : '',
			'words'   => class_exists( 'ZEST_Desk_Screen_Words' ) ? (object) ZEST_Desk_Screen_Words::all() : (object) array(),
		);
	}

	/** The desk's scripts and styles for this page, with what they are given; for its own tile, and for Estimates (ZEST_Desk_Door). */
	public static function enqueue( int $user_id ): array {
		$kit = wp_script_is( 'zdz-kit-js', 'registered' ) || wp_script_is( 'zdz-kit-js', 'enqueued' );
		wp_enqueue_style( 'zest-desk', ZEST_URL . 'assets/css/desk.css', array(), zest_asset_ver( 'assets/css/desk.css' ) );
		wp_enqueue_script( 'zest-desk', ZEST_URL . 'assets/js/desk.js', $kit ? array( 'zdz-kit-js' ) : array(), zest_asset_ver( 'assets/js/desk.js' ), true );
		if ( self::is_admin( $user_id ) ) {   // the Admin panel's part about the sealed history
			wp_enqueue_script( 'zest-desk-history', ZEST_URL . 'assets/js/desk-history.js', array( 'zest-desk' ), zest_asset_ver( 'assets/js/desk-history.js' ), true );
		}
		$data = self::page_data( $user_id );
		wp_localize_script( 'zest-desk', 'zestDesk', $data );
		return $data;
	}

	/** The widget's skeleton; desk.js draws the rest. */
	public static function render( int $user_id ): string {
		if ( ! self::may_use( $user_id ) ) {
			return '<p>' . esc_html( self::not_yours() ) . '</p>';
		}
		$data = self::enqueue( $user_id );
		return '<div id="zest-desk" class="zest-desk" data-nonce="' . esc_attr( $data['nonce'] ) . '" data-ajax="' . esc_url( $data['ajaxurl'] ) . '"></div>';
	}

	private static function not_yours(): string {
		return __( 'The desk is not available for this account.', 'zorderz' );
	}

	/* ------------------------------------------------------------------ one request */

	/** The end of a request: its JSON answer (the tests: $request->reply(), which must not return). */
	private static function reply( bool $ok, array $data, int $status = 200 ): void {
		if ( null !== self::$request ) {
			self::$request->reply( $ok, $data, $status );
		} elseif ( $ok ) {
			wp_send_json_success( $data, $status );
		} else {
			wp_send_json_error( $data, $status );
		}
	}

	private static function answer( array $data ): void {
		self::reply( true, $data );
	}

	/** Every request: signed in, the nonce, the desk on and allowed; answers the user id or ends the request. */
	private static function gate( bool $admin = false ): int {
		$uid = (int) get_current_user_id();
		if ( $uid <= 0 || ! ( null !== self::$request ? self::$request->nonce( self::NONCE ) : check_ajax_referer( self::NONCE, 'nonce', false ) ) ) {
			self::reply( false, array( 'message' => __( 'Your session has expired. Reload the page and try again.', 'zorderz' ) ), 403 );
		}
		if ( ! self::may_use( $uid ) ) {
			self::reply( false, array( 'message' => self::not_yours() ), 403 );
		}
		if ( $admin && ! self::is_admin( $uid ) ) {
			self::reply( false, array( 'message' => __( 'Only an administrator can do that.', 'zorderz' ) ), 403 );
		}
		return $uid;
	}

	/** Ends the request with a refusal the screen shows as it is; `code` is what the screen acts on. */
	private static function fail( string $message, int $status = 200, string $code = '', array $extra = array() ): void {
		$data = array( 'message' => self::$fail_lead . $message );
		if ( '' !== $code ) {
			$data['code'] = $code;
		}
		self::reply( false, array_merge( $extra, $data ), $status );
	}

	private static function not_found(): void {
		self::fail( __( 'That document was not found.', 'zorderz' ) );
	}

	/** What decides who sees a document could not be read just now: said so, never "not found". */
	private static function read_failed(): void {
		self::fail( __( 'This document could not be checked just now. Try again in a minute.', 'zorderz' ), 200, 'read_failed' );
	}

	/** A gateway refusal to the screen, or the result. */
	private static function must( array $r ) {
		if ( empty( $r['ok'] ) ) {
			self::fail( (string) ( $r['message'] ?? __( 'Something went wrong. Try again.', 'zorderz' ) ), 200, (string) ( $r['error'] ?? '' ) );
		}
		return $r['result'];
	}

	/** One posted field as text, cut to $max characters ('' when it is not text). */
	private static function arg( string $k, int $max = 500 ): string {
		if ( null !== self::$given ) {
			$v = self::$given[ $k ] ?? '';
		} else {
			$v = isset( $_POST[ $k ] ) ? wp_unslash( $_POST[ $k ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- gate() checked the nonce first; every caller cleans the value for its own field (line(), text(), a pattern)
		}
		return self::mb_cut( is_scalar( $v ) ? (string) $v : '', $max );
	}

	/** Was this field sent at all? */
	private static function sent( string $k ): bool {
		return null !== self::$given ? isset( self::$given[ $k ] ) : isset( $_POST[ $k ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- gate() checked the nonce first; only its being there is read
	}

	/* ------------------------------------------------------------------ locks and counters, one database step each */

	/**
	 * A lock taken in one step (INSERT IGNORE on wp_options): this request's own stamp when it got it, '' when another
	 * holds it. A lock older than $ttl seconds is taken over (its request is gone).
	 */
	private static function take_once( string $key, int $ttl ): string {
		global $wpdb;
		$name  = '_zest_once_' . md5( $key );
		$now   = time();
		$stamp = $now . ':' . bin2hex( random_bytes( 6 ) );
		$got   = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $stamp ) );
		if ( 1 === (int) $got ) {
			return $stamp;
		}
		$old = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
		if ( '' !== $old && (int) $old < $now - $ttl
			&& 1 === (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $stamp, $name, $old ) ) ) {
			return $stamp;
		}
		return '';
	}

	/** Gives back a lock this request took, and only that one: a lock taken over since stays its new holder's. */
	private static function release_once( string $key, string $stamp ): void {
		global $wpdb;
		if ( '' !== $stamp ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", '_zest_once_' . md5( $key ), $stamp ) );
		}
	}

	/** This person's counters for the current clock hour and day (UTC), with their limits. */
	private static function mail_keys( int $uid ): array {
		return array(
			'_zest_mails_h_' . $uid . '_' . gmdate( 'YmdH' ) => self::limit( 'emails_hour' ),
			'_zest_mails_d_' . $uid . '_' . gmdate( 'Ymd' )  => self::limit( 'emails_day' ),
		);
	}

	/**
	 * One more email in this person's hour and day ($by 1), counted by the database before the send, so presses side by side
	 * cannot all slip under the limit; or one given back ($by -1), to the very hour and day it was taken from ($keys). Answers
	 * '' within the limits, else the refusal (its slot already given back).
	 */
	private static function count_email( int $uid, int $by, array $keys ): string {
		global $wpdb;
		$over = false;
		foreach ( $keys as $name => $max ) {
			$wpdb->query( $wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = GREATEST(CAST(option_value AS SIGNED) + %d, 0)",
				$name, (string) max( 0, $by ), $by
			) );
			if ( $by > 0 && (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ) > $max ) {
				$over = true;
			}
		}
		if ( $by > 0 ) {
			foreach ( array_keys( $keys ) as $name ) {   // older hours and days are done with (fixed width: text order is time order)
				$prefix = substr( $name, 0, (int) strrpos( $name, '_' ) + 1 );
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name < %s", $wpdb->esc_like( $prefix ) . '%', $name ) );
			}
		}
		if ( ! $over ) {
			return '';
		}
		self::count_email( $uid, -1, $keys );
		/* translators: 1: emails an hour, 2: emails a day */
		return sprintf( __( 'You have sent the desk\'s limit of emails for now (%1$d in an hour, %2$d in a day). An administrator can send it from their own account.', 'zorderz' ), self::limit( 'emails_hour' ), self::limit( 'emails_day' ) );
	}

	/** Who did what on the desk, in the platform's activity log: numbers, ids and codes only, never a name or an address. */
	private static function audit( int $uid, string $action, string $words, array $meta = array() ): void {
		if ( ! class_exists( 'ZDZ_Admin_Dashboard' ) || ! method_exists( 'ZDZ_Admin_Dashboard', 'log_action' ) ) {
			return;
		}
		try {
			ZDZ_Admin_Dashboard::log_action( $uid, 'desk_' . $action, 'Document desk: ' . $words, self::APP_ID, $meta );
		} catch ( \Throwable $e ) {
			self::log( 'the activity log refused a line (' . get_class( $e ) . ').' );
		}
	}

	/** The error log: numbers, ids and codes only. */
	private static function log( string $words ): void {
		error_log( 'Zorderz Estimates (desk): ' . $words );
	}

	/** A document number as it may stand in a log line. */
	private static function safe_number( string $number ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9\-]/', '', $number ), 0, 40 );
	}

	/** A refusal code as it may stand in a log line or an answer. */
	private static function safe_code( string $code, int $max = 40 ): string {
		return substr( (string) preg_replace( '/[^a-z_]/', '', strtolower( $code ) ), 0, $max );
	}

	/* ------------------------------------------------------------------ shapes and words shared by every part */

	/** An id in the billing system: opaque text, never a sentence or an address. */
	public static function fb_id_ok( $v ): bool {
		return is_scalar( $v ) && 1 === preg_match( '/^[0-9A-Za-z_.:-]{1,64}\z/', (string) $v ) && ! in_array( (string) $v, array( '0', 'manual' ), true );
	}

	/** A document number of the billing system, as the store takes one. */
	public static function fb_number_ok( $v ): bool {
		return is_scalar( $v ) && ZDZ_Doc_Number::ok( (string) $v );
	}

	/** Is a billing system connected that can take the desk's documents? */
	public static function billing_connected(): bool {
		if ( ! class_exists( 'ZEST_Desk_Catchup' ) || ! method_exists( 'ZEST_Desk_Catchup', 'available' ) ) {
			return false;
		}
		try {
			return (bool) ZEST_Desk_Catchup::available();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** The billing system as the screens name it: its own name when it has one here, else "the billing system". */
	public static function billing_name(): string {
		$n = '';
		if ( class_exists( 'ZEST_Desk_Catchup' ) && method_exists( 'ZEST_Desk_Catchup', 'billing_label' ) ) {
			try {
				$n = trim( (string) ZEST_Desk_Catchup::billing_label() );
			} catch ( \Throwable $e ) {
				$n = '';   // only a name: a request never stops for it
			}
		}
		return '' !== $n ? $n : __( 'the billing system', 'zorderz' );
	}

	/** Are this row's numbers temporary: a billing system will give the document its own number later? */
	private static function temporary( bool $linked ): bool {
		return ! $linked && self::billing_connected();
	}

	/** Today's date in the site's own time zone (or that of $ts). */
	private static function day( string $format = 'Y-m-d', ?int $ts = null ): string {
		$ts = null === $ts ? time() : $ts;
		return function_exists( 'wp_date' ) ? (string) wp_date( $format, $ts ) : gmdate( $format, $ts );
	}

	private static function mb_len( string $s ): int {
		return function_exists( 'mb_strlen' ) ? (int) mb_strlen( $s ) : strlen( $s );
	}

	private static function mb_cut( string $s, int $n ): string {
		return function_exists( 'mb_substr' ) ? (string) mb_substr( $s, 0, $n ) : substr( $s, 0, $n );
	}

	private static function lower( string $s ): string {
		return function_exists( 'mb_strtolower' ) ? (string) mb_strtolower( $s ) : strtolower( $s );
	}

	/** Tag characters kept only inside a flag: a run of them right after U+1F3F4 that ends in U+E007F. */
	private static function tags_in_flags_only( string $v ): string {
		return (string) preg_replace( '/(\x{1F3F4}[\x{E0020}-\x{E007E}]+\x{E007F})|[\x{E0020}-\x{E007F}]+/u', '$1', $v );
	}

	/**
	 * One line of plain text, the one rule for everything typed on one line: a tab or any line break is a space; every other
	 * control and format character is taken out (see INVISIBLE); runs of spaces are one space, trimmed. Nothing else is
	 * changed ("Shelf <12in wide" stays whole): every value is escaped where it is shown. $nfc also composes accents (an "e"
	 * and a combining accent read as the one letter they show); it is for comparing two texts only, never for what is kept.
	 */
	public static function plain( string $v, bool $nfc = false ): string {
		$v = (string) preg_replace( '/[\t\n\x0B\f\r\x{0085}\x{2028}\x{2029}]+/u', ' ', $v );
		$v = self::tags_in_flags_only( (string) preg_replace( '/' . self::INVISIBLE . '+/u', '', $v ) );
		if ( $nfc && '' !== $v && class_exists( 'Normalizer' ) ) {
			$n = Normalizer::normalize( $v, Normalizer::FORM_C );
			$v = is_string( $n ) ? $n : $v;
		}
		return trim( (string) preg_replace( '/\s+/u', ' ', $v ) );
	}

	/** plain(), cut to $max characters. */
	private static function line( $v, int $max ): string {
		return self::mb_cut( self::plain( is_scalar( $v ) ? (string) $v : '' ), $max );
	}

	/** Several lines of plain text, cut to $max characters. */
	private static function text( $v, int $max ): string {
		$v = str_replace( array( "\r\n", "\r" ), "\n", is_scalar( $v ) ? (string) $v : '' );
		return self::mb_cut( trim( (string) preg_replace( '/[\x00-\x08\x0B-\x1F\x7F]+/u', ' ', $v ) ), $max );
	}

	/** Gate and lockbox codes cut from anything printed or emailed (as every write to the billing system is). */
	public static function cut_text( string $s ): string {
		return self::cut( $s );
	}

	private static function cut( $s ): string {
		$s = (string) $s;
		if ( class_exists( 'ZEST_Sealed' ) && method_exists( 'ZEST_Sealed', 'cut' ) ) {
			try {
				return (string) ZEST_Sealed::cut( $s );
			} catch ( \Throwable $e ) {
				self::$unchecked = true;   // nothing goes to a customer in this request
				self::log( 'the gate-code finder failed (' . get_class( $e ) . ').' );
				return '';
			}
		}
		return $s;
	}
}
