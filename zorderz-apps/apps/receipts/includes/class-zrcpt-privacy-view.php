<?php
/**
 * ZRCPT_Privacy_View -- test receipts for an account in Privacy View (ZDZ_Privacy_View), and nothing else of Receipts.
 *
 * A receipt is made from a real customer's invoice, so an account in Privacy View has none of Receipts. An administrator
 * can open one thing to it (Receipts settings, "Test receipts in Privacy View": option zrcpt_privacy_view_mode, off by
 * default): making TEST receipts, to try the whole road from photos to Review & Approve to the email.
 *
 *   made from  a test Project (one the Jobs app says an administrator marked as a test or, while Jobs has no such
 *              answer, one whose customer carries the business's test mark): its made-up customer and address, ITS OWN
 *              photos (tied to it for certain, and to nothing but test Projects), and the count and day the account types;
 *   built      like a real one (ZRCPT_Receipt_Builder), at most MAX_PER_DAY a day;
 *   never      the billing system, the CRM, the link written back onto an invoice, the shop's colour record, the house
 *              check, or a customer's email address;
 *   Send       emails ONLY the administrator the account may message (ZDZ_Privacy_View::dm_partner()), never a customer;
 *   seen by    only the account and that administrator, and never counted.
 *
 * THE SEPARATE POST TYPE IS THE FENCE. A test receipt is a post of its own type (ZRCPT_Receipt::TEST_POST_TYPE). Every
 * list, count, match and check, here and in other apps (History, Manage Receipts, the address, name and invoice match
 * that decides which receipt a generate updates, the used-photo index, the same-day houses), asks for the real type, so
 * a test receipt is in none of them, and a real generate can never update one. Only the link's lookup when asked to, the
 * permalink filter and this class know it.
 *
 * THE LOCK IS RECEIPTS' OWN, not only the platform's (the account may hold every administrator capability). guard()
 * reads each wp-admin request the way WordPress routes it, and refuses the account Receipts' pages, handlers, settings
 * form and receipt screens, anything that names a receipt type or holds a receipt's id (at any level), core's menu and
 * Customizer requests (they read any post by its type or id), and export.php, options.php, nav-menus.php and
 * customize.php whole. no_rest() does the same for REST and no_customize() for the Customizer's preview; no_post_caps()
 * makes WordPress's own "may edit, delete or read this receipt?" say no; keep_option() keeps Receipts' settings as they
 * are; no_receipt_parent() never lets a receipt become a page's parent; the permalink filter never hands the account the
 * link of a receipt it may not open; and Receipts' wp-admin pages are not registered for it. For everyone, on the site
 * only: a menu item made of a receipt is not shown. Without the platform's class, the platform's mark on the account
 * still makes it that account (on()), and then nothing is served to it.
 *
 * THE ACCOUNT'S SEVEN REQUESTS, each with exactly its FIELDS (everything else of Receipts is refused on admin_init):
 *   zrcpt_pv_list      its test receipts                                    (also its administrator: the account's)
 *   zrcpt_pv_new       the test Projects it may use; one Project's name, street and photos
 *   zrcpt_pv_generate  one test receipt
 *   zrcpt_pv_detail    Review & Approve's preview of its own test receipt   (with the hash it must send back)
 *   zrcpt_pv_approve   the real approval rule: the stored page's hash, scrolled and ticked
 *   zrcpt_pv_send      to its administrator only, approved and unchanged since
 *   zrcpt_pv_remove    for good                                             (also its administrator: the account's)
 *
 * WHAT THE ACCOUNT IS SENT is built again here from a list of fields (code_reply()): every free text without a file's
 * address, no email address, no user id, no raw photo address. A failure is a fixed sentence; the reason goes to the
 * site's log. A test receipt opens only while its Project is still a test (may_open()); otherwise it is a bare row the
 * account can only remove. Its page and photos carry only the receipt's own recorded photos, checked again as test-only,
 * each through the receipt's link and drawn again from its pixels (no location, no camera data); every other uploads
 * address and every inline image is taken out; the page keeps the platform's mask. If the platform cannot do these, the
 * account is refused, never sent the file. Anyone else with a test receipt's link sees its recorded photos only, and
 * every view says TEST.
 *
 * A Project's id is text (26 characters), never a number.
 *
 * @package Zorderz\Receipts
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZRCPT_Privacy_View {

	/** off | test: whether an account in Privacy View may make test receipts. */
	const MODE_OPTION = 'zrcpt_privacy_view_mode';

	/** The only requests of Receipts an account in Privacy View may make, each with the only fields it may carry. */
	const FIELDS = array(
		'zrcpt_pv_list'     => array(),
		'zrcpt_pv_new'      => array( 'project_id' ),
		'zrcpt_pv_generate' => array( 'project_id', 'install_date', 'units', 'colour', 'material', 'media_ids' ),
		'zrcpt_pv_detail'   => array( 'post_id' ),
		'zrcpt_pv_approve'  => array( 'post_id', 'confirm', 'html_hash' ),
		'zrcpt_pv_send'     => array( 'post_id' ),
		'zrcpt_pv_remove'   => array( 'post_id' ),
	);

	/** The two the account's administrator may run too: see the account's test receipts and remove one. */
	const ADMIN_ACTIONS = array( 'zrcpt_pv_list', 'zrcpt_pv_remove' );

	const MAX_PER_DAY  = 5;    // test receipts a day
	const MAX_SENDS    = 10;   // test emails to the administrator a day
	const MAX_PHOTOS   = 24;   // photos on one test receipt
	const MAX_UNITS    = 200;
	const MAX_PROJECTS = 20;   // test Projects offered
	const MAX_LIST     = 30;   // test receipts listed

	/** The platform's output filter: the account's pages keep it (and only it) on the way out. */
	const NET_HANDLER = 'ZDZ_Privacy_View::filter_output';

	/** The platform's own mark on the account, read when the platform's class is not there. */
	const META = 'zdz_privacy_view';

	/** Receipts' wp-admin pages, by a piece of their slug. */
	const PAGES = array( 'zrcpt', 'zorderz-manage' );

	/** The meta capabilities WordPress asks about one post (the editor, quick edit, the heartbeat's nonces, trash, delete). */
	const POST_CAPS = array( 'edit_post', 'edit_page', 'delete_post', 'delete_page', 'read_post', 'read_page', 'publish_post', 'edit_post_meta', 'delete_post_meta', 'add_post_meta' );

	/**
	 * WordPress's menu requests read any post of any registered type, by the type's name or by an id, and never ask "may
	 * read this post?". The account has no menus to build: they are refused to it outright.
	 */
	const MENU_AJAX = array( 'menu-quick-search', 'add-menu-item', 'menu-get-metabox', 'load-available-menu-items-customizer', 'search-available-menu-items-customizer' );

	/**
	 * wp-admin files refused to the account whole: the export (for any value that is not a type's name it exports every
	 * type), the settings form (it writes any option, and its page shows them all), the menu screen and the Customizer (a
	 * menu item made of a receipt by its id alone shows its title and, on the site, its link).
	 */
	const ADMIN_FILES = array( 'export.php', 'options.php', 'nav-menus.php', 'customize.php' );

	/** The fields that name a post by its id: a receipt's id in any of them is refused to the account. */
	const ID_KEYS = array( 'post', 'post_ID', 'post_id', 'ids', 'p', 'page_id', 'ID', 'object_id', 'menu-item-object-id', 'parent', 'parent_id', 'post_parent' );

	/** REST's fields that tie a request to another post (a page's parent, an upload's post, a menu item's object). */
	const REST_ID_KEYS = array( 'parent', 'post', 'post_parent', 'object_id' );

	/** The Customizer's fields: a request carrying one is the Customizer's. */
	const CUSTOMIZE_KEYS = array( 'customized', 'customize_changeset_uuid', 'wp_customize', 'customize_messenger_channel', 'customize_theme', 'customize_autosaved' );

	/** The attributes whose value a browser loads: an inline address in one is replaced whole. */
	const URL_ATTRS = array( 'src', 'srcset', 'href', 'xlink:href', 'poster', 'background', 'lowsrc', 'dynsrc', 'data', 'imagesrcset', 'style' );

	/**
	 * Receipts' own options, kept as they are whatever route writes them as the account: its settings and words, and the
	 * approval cutoff (moved later, every receipt never reviewed would be public).
	 */
	const KEPT_OPTIONS = array( 'zrcpt_options', 'zrcpt_approval_cutoff_gmt', self::MODE_OPTION, 'zrcpt_wording', 'zrcpt_cards', 'zrcpt_line_words', 'zrcpt_link_labels' );

	/**
	 * One inline data: address, whatever its header (;charset=, ;base64, spaces) and however its bytes are written, with
	 * any run of base64 after a line break. A type is letters/letters ("data: 5/8; black, 2" in a sentence is not one).
	 */
	const DATA_URL = '#\bdata:(?:\s*[a-z]+/[a-z0-9.+\-]+)?(?:\s*;[^,"\'<>()]{0,200})?,[^"\'\s<>()]*(?:\s+[A-Za-z0-9+/=%]{16,})*#i';

	/** Where an address starts with "data:" and goes on as one (a type, ";" or ","). */
	const DATA_START = '#(?:^|[\s,(:"\'])data:\s*(?:[a-z]+/|;|,)#i';

	private static $booted = false;

	/** Per request: is this photo on test Projects only? */
	private static $test_only = array();

	/**
	 * Hooked when the app's files load, so the platform finds the app's part whenever it asks (its gate runs before any
	 * app boots).
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;
		add_filter( 'zdz_privacy_view_allowed_apps', array( __CLASS__, 'allowed_apps' ) );
		add_filter( 'zdz_privacy_view_allowed_ajax', array( __CLASS__, 'allowed_ajax' ) );
		add_filter( 'zdz_privacy_view_ajax_keys', array( __CLASS__, 'ajax_keys' ) );
		add_filter( 'zdz_privacy_view_app_only', array( __CLASS__, 'allowed_apps' ) );
		add_filter( 'zdz_privacy_view_net_actions', array( __CLASS__, 'net_actions' ) );
		add_filter( 'zdz_privacy_view_app_phrases', array( __CLASS__, 'app_phrases' ) );
		add_filter( 'zdz_privacy_view_front_pages', array( __CLASS__, 'front_pages' ) );
		add_filter( 'zdz_privacy_view_secret_links', array( __CLASS__, 'secret_links' ) );

		add_action( 'admin_init', array( __CLASS__, 'guard' ), 0 );
		add_filter( 'map_meta_cap', array( __CLASS__, 'no_post_caps' ), 99, 4 );
		add_action( 'export_wp', array( __CLASS__, 'no_export' ), 0 );
		foreach ( self::KEPT_OPTIONS as $o ) {
			add_filter( 'pre_update_option_' . $o, array( __CLASS__, 'keep_option' ), 0, 2 );
		}
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'no_rest' ), 0, 3 ); // REST never fires admin_init
		add_action( 'setup_theme', array( __CLASS__, 'no_customize' ), 0 );     // the Customizer's preview is a page of the site
		add_filter( 'wp_insert_post_parent', array( __CLASS__, 'no_receipt_parent' ), 99, 2 );
		add_filter( 'wp_setup_nav_menu_item', array( __CLASS__, 'no_receipt_menu_item' ), 99 );
		foreach ( array_keys( self::FIELDS ) as $a ) {
			add_action( 'wp_ajax_' . $a, array( __CLASS__, 'handle' ) ); // signed in only: there is no nopriv twin
		}
	}

	/* ================================================================== the switch and the platform's lists */

	/** Has an administrator opened test receipts to accounts in Privacy View? Anything unreadable is no. */
	public static function open(): bool {
		return 'test' === get_option( self::MODE_OPTION, 'off' );
	}

	private static function app_id(): string {
		return defined( 'ZRCPT_APP_ID' ) ? (string) ZRCPT_APP_ID : 'receipts';
	}

	public static function allowed_apps( $apps ) {
		$apps = is_array( $apps ) ? $apps : array();
		return self::open() && ! in_array( self::app_id(), $apps, true ) ? array_merge( $apps, array( self::app_id() ) ) : $apps;
	}

	public static function allowed_ajax( $actions ) {
		$actions = is_array( $actions ) ? $actions : array();
		return self::open() ? array_values( array_unique( array_merge( $actions, array_keys( self::FIELDS ) ) ) ) : $actions;
	}

	public static function ajax_keys( $rows ) {
		$rows = is_array( $rows ) ? $rows : array();
		return self::open() ? array_merge( $rows, self::FIELDS ) : $rows;
	}

	/** The replies whose free text the second reader checks too. The detail's page is left to the rules alone. */
	public static function net_actions( $actions ) {
		$actions = is_array( $actions ) ? $actions : array();
		if ( ! self::open() ) {
			return $actions;
		}
		foreach ( array_keys( self::FIELDS ) as $a ) {
			if ( 'zrcpt_pv_detail' === $a ) {
				$actions[ $a ] = array( 'skip' => array( 'display_html' ) );
			} else {
				$actions[] = $a;
			}
		}
		return $actions;
	}

	/** Phrases a test receipt and its screen write themselves: never a customer's words. */
	public static function app_phrases( $phrases ) {
		$phrases = is_array( $phrases ) ? $phrases : array();
		if ( ! self::open() ) {
			return $phrases;
		}
		$own = array( 'Completed Work', 'Completed Job', 'What was done', 'Photos of the work', 'Print this page', 'Test receipt', 'Test receipts', 'New test receipt', 'Test Project', 'Privacy View', 'Needs approval', 'Your administrator' );
		foreach ( class_exists( 'ZRCPT_Receipt_Builder' ) ? array_merge( ZRCPT_Receipt_Builder::wording_defaults(), ZRCPT_Receipt_Builder::configured_wording() ) : array() as $s ) {
			$own[] = rtrim( (string) $s, '.' );
		}
		return array_values( array_unique( array_merge( $phrases, array_filter( $own, static function ( $p ) {
			return strlen( $p ) <= 60 && 1 === preg_match( "/\A[A-Za-z][A-Za-z ,.'&\/()\-]* [A-Za-z ,.'&\/()\-]+\z/", $p );
		} ) ) ) );
	}

	/** The one page of the site the account may open here: its own test receipt's, and that receipt's photos. */
	public static function front_pages( $rows ) {
		$rows = is_array( $rows ) ? $rows : array();
		if ( self::open() ) {
			$rows[] = array(
				'path' => '#^/receipt/([a-z-]{5,200})/?$#',
				'keys' => array( ZRCPT_Photo_Route::QUERY => '/\A[a-f0-9]{16}\z/' ),
				'one'  => true,
				'ok'   => array( __CLASS__, 'front_ok' ),
			);
		}
		return $rows;
	}

	/** Asked by the platform's gate, before WordPress has registered anything: the database only. */
	public static function front_ok( $match ): bool {
		try {
			return self::page_ok( is_array( $match ) ? (string) ( $match[1] ?? '' ) : '' );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** A receipt's link is a key to a customer's page: it is taken out of everything the account is sent, always. */
	public static function secret_links( $rows ) {
		$rows   = is_array( $rows ) ? $rows : array();
		$rows[] = array( 'path' => 'receipt', 'query' => 'zrcpt_receipt_path', 'key' => 'words', 'whole' => 4, 'words' => array( 'ZRCPT_Receipt', 'share_wordlist' ) );
		return $rows;
	}

	/* ================================================================== who */

	/** Is $uid (or the signed-in person) an account in Privacy View? If that cannot be asked: yes, for this request. */
	public static function on( $uid = null ): bool {
		if ( ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'is_on' ) ) {
			$u = null === $uid ? (int) get_current_user_id() : (int) $uid;
			return $u > 0 && '1' === (string) get_user_meta( $u, self::META, true );
		}
		try {
			return (bool) ( null === $uid ? ZDZ_Privacy_View::is_on() : ZDZ_Privacy_View::is_on( (int) $uid ) );
		} catch ( \Throwable $e ) {
			return null === $uid || (int) $uid === (int) get_current_user_id();
		}
	}

	/** The administrator the account may message; 0 when none is chosen or the platform cannot say. */
	public static function admin_id(): int {
		try {
			return class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'dm_partner' ) ? (int) ZDZ_Privacy_View::dm_partner() : 0;
		} catch ( \Throwable $e ) {
			return 0;
		}
	}

	/** Is $uid that administrator, signed in as themselves? */
	public static function is_account_admin( int $uid ): bool {
		return $uid > 0 && $uid === self::admin_id() && ! self::on( $uid );
	}

	/* ================================================================== the lock */

	/** What the account reads where Receipts is closed to it. */
	public static function refused(): string {
		return __( 'Not available in Privacy View.', 'zorderz' );
	}

	/**
	 * Receipts' own lock, on admin_init first of all: before any request's own handler, and behind the platform's look.
	 * admin-ajax.php routes by the action exactly as sent, so that is what is read for it.
	 */
	public static function guard(): void {
		if ( ! self::on() ) {
			return; // nobody else's request is read here
		}
		if ( ! wp_doing_ajax() ) {
			if ( self::admin_request_is_ours() ) {
				wp_die( esc_html( self::refused() ), '', array( 'response' => 403 ) );
			}
			return;
		}
		$act = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? strtolower( trim( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only compared, to recognise Receipts' own requests; admin-ajax.php routes by it as sent
		if ( isset( self::FIELDS[ $act ] ) && self::open() ) {
			return; // the seven decide for themselves (handle(), may_open())
		}
		if ( 0 === strpos( $act, 'zrcpt' ) || in_array( $act, self::MENU_AJAX, true ) || 0 === strpos( $act, 'customize' )
			|| self::names_ours( array( $_GET, $_POST ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- only looked through for a receipt type's name, to refuse it
			wp_send_json_error( self::refused(), 403 );
		}
	}

	/**
	 * The Customizer and its preview are refused to the account. Who is signed in is asked only for the Customizer's own
	 * requests: asked this early on every request, it would turn off application-password sign-ins for REST.
	 */
	public static function no_customize(): void {
		foreach ( self::CUSTOMIZE_KEYS as $k ) {
			if ( isset( $_GET[ $k ] ) || isset( $_POST[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing -- only looked for
				if ( self::on() ) {
					wp_die( esc_html( self::refused() ), '', array( 'response' => 403 ) );
				}
				return;
			}
		}
	}

	/** Is this the type of a receipt, real or test? */
	private static function is_ours( $post_id ): bool {
		return in_array( (string) get_post_type( (int) $post_id ), array( ZRCPT_Receipt::POST_TYPE, ZRCPT_Receipt::TEST_POST_TYPE ), true );
	}

	/** As the account, a receipt is never made a page's parent: the page's address would carry the receipt's. */
	public static function no_receipt_parent( $parent, $post_id = 0 ) {
		return (int) $parent > 0 && self::is_ours( $parent ) && self::on() ? 0 : $parent;
	}

	/**
	 * A menu item made of a receipt (by its id, under any type) is never shown on the site and carries neither its title
	 * nor its link, for anyone: receipts are not offered to menus, so WordPress's own screens never make one. An
	 * administrator's Menus screen is left as WordPress shows it.
	 */
	public static function no_receipt_menu_item( $item ) {
		if ( is_object( $item ) && 'post_type' === (string) ( $item->type ?? '' ) && ! empty( $item->object_id ) && ! is_admin() && self::is_ours( $item->object_id ) ) {
			$item->url      = '';
			$item->title    = '';
			$item->_invalid = true; // the site leaves an invalid item out
		}
		return $item;
	}

	/**
	 * Does any key or value of these request fields name a receipt type? A menu search sends it inside a longer value, the
	 * Customizer in a nested one. More than 10,000 fields is more than the account sends: refused.
	 */
	public static function names_ours( array $fields ): bool {
		$stack = array( $fields );
		$n     = 0;
		while ( $stack ) {
			foreach ( (array) array_pop( $stack ) as $k => $v ) {
				if ( ++$n > 10000 || false !== stripos( (string) $k, ZRCPT_Receipt::POST_TYPE ) ) {
					return true;
				}
				if ( is_array( $v ) ) {
					$stack[] = $v;
				} elseif ( is_scalar( $v ) && false !== stripos( (string) $v, ZRCPT_Receipt::POST_TYPE ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Does any of $keys, in these field sets (every level down), hold a receipt's id? More than 200 ids is more than the
	 * account sends: refused.
	 */
	public static function ids_ours( array $sets, array $keys ): bool {
		$ids   = array();
		$stack = $sets;
		$n     = 0;
		while ( $stack ) {
			foreach ( (array) array_pop( $stack ) as $k => $v ) {
				if ( ++$n > 10000 ) {
					return true;
				}
				if ( in_array( (string) $k, $keys, true ) ) {
					foreach ( is_array( $v ) ? $v : ( is_scalar( $v ) ? explode( ',', (string) $v ) : array() ) as $one ) {
						if ( is_scalar( $one ) && (int) $one > 0 ) {
							$ids[ (int) $one ] = true;
						}
					}
				}
				if ( is_array( $v ) ) {
					$stack[] = $v;
				}
			}
		}
		if ( count( $ids ) > 200 ) {
			return true;
		}
		foreach ( array_keys( $ids ) as $id ) {
			if ( self::is_ours( $id ) ) {
				return true;
			}
		}
		return false;
	}

	/** REST: the menu items route, or any request naming a receipt type or a receipt. */
	public static function no_rest( $result, $server = null, $request = null ) {
		if ( null !== $result || ! is_object( $request ) || ! method_exists( $request, 'get_route' ) || ! self::on() ) {
			return $result;
		}
		$args = method_exists( $request, 'get_params' ) ? (array) $request->get_params() : array();
		if ( 0 === strpos( strtolower( (string) $request->get_route() ), '/wp/v2/menu-items' ) || self::names_ours( array( $args ) ) || self::ids_ours( array( $args ), self::REST_ID_KEYS ) ) {
			return new WP_Error( 'rest_forbidden', self::refused(), array( 'status' => 403 ) );
		}
		return $result;
	}

	/** The wp-admin file this request is ("export.php"). */
	private static function admin_file(): string {
		$f = isset( $GLOBALS['pagenow'] ) && is_string( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';
		if ( '' === $f ) {
			$self = (string) ( $_SERVER['PHP_SELF'] ?? ( $_SERVER['SCRIPT_NAME'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only matched against a file name on the next line
			$f    = preg_match( '#/wp-admin/([^/?]+\.php)#i', $self, $m ) ? $m[1] : '';
		}
		return strtolower( trim( $f ) );
	}

	/**
	 * Is this wp-admin request (a page, admin-post, a post screen, the settings form) one of Receipts' own? Read the way
	 * WordPress routes it, not only as sent: admin.php runs plugin_basename() on ?page= before admin_init, and takes every
	 * ".php" out of a page's name; admin-post.php runs sanitize_text_field() on the action after it; post.php takes the
	 * post from ?post= or post_ID, in GET even when the POST holds another. So each is read in every spelling, and a page
	 * or an action that so much as names one of Receipts' is refused.
	 */
	public static function admin_request_is_ours(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nothing here is used: the request is only looked at, in every spelling, to decide whether to refuse it
		if ( in_array( self::admin_file(), self::ADMIN_FILES, true ) ) {
			return true;
		}
		$pages = isset( $GLOBALS['plugin_page'] ) && is_string( $GLOBALS['plugin_page'] ) ? array( $GLOBALS['plugin_page'] ) : array();
		if ( isset( $_GET['page'] ) && is_string( $_GET['page'] ) ) {
			$raw     = (string) wp_unslash( $_GET['page'] );
			$pages[] = $raw;
			$pages[] = (string) plugin_basename( $raw );
		}
		foreach ( $pages as $pg ) {
			$pg = str_replace( '.php', '', strtolower( $pg ) );
			foreach ( self::PAGES as $ours ) {
				if ( false !== strpos( $pg, $ours ) ) {
					return true;
				}
			}
		}
		foreach ( array( 'action', 'action2' ) as $k ) {
			$raw = isset( $_REQUEST[ $k ] ) && is_string( $_REQUEST[ $k ] ) ? (string) wp_unslash( $_REQUEST[ $k ] ) : '';
			foreach ( array( $raw, (string) sanitize_text_field( $raw ), rawurldecode( $raw ) ) as $a ) {
				if ( false !== strpos( strtolower( $a ), 'zrcpt' ) ) {
					return true;
				}
			}
		}
		if ( self::names_ours( array( $_GET, $_POST ) ) ) {
			return true;
		}
		foreach ( array( $_GET, $_POST ) as $src ) {
			if ( isset( $src['option_page'] ) && is_string( $src['option_page'] ) && false !== strpos( strtolower( $src['option_page'] ), ZRCPT_Receipt::OPTION_GROUP ) ) {
				return true; // Receipts' settings form, wherever it is posted
			}
		}
		return self::ids_ours( array( $_GET, $_POST ), self::ID_KEYS );
		// phpcs:enable
	}

	/** WordPress's own checks on one receipt (either type) say no for the account. The seven never ask these. */
	public static function no_post_caps( $caps, $cap, $user_id = 0, $args = array() ) {
		if ( ! in_array( $cap, self::POST_CAPS, true ) || ! is_array( $args ) || empty( $args[0] ) ) {
			return $caps;
		}
		$id = is_object( $args[0] ) ? (int) ( $args[0]->ID ?? 0 ) : ( is_scalar( $args[0] ) ? (int) $args[0] : 0 );
		return $id > 0 && self::is_ours( $id ) && self::on( (int) $user_id ) ? array( 'do_not_allow' ) : $caps;
	}

	/** Tools, Export is refused to the account whole, whatever it says it exports. */
	public static function no_export( $args = array() ): void {
		if ( self::on() ) {
			wp_die( esc_html( self::refused() ), '', array( 'response' => 403 ) );
		}
	}

	/** Receipts' settings never change as the account, whatever route writes them. */
	public static function keep_option( $new, $old = null ) {
		return self::on() ? $old : $new;
	}

	/* ================================================================== the seven requests */

	public static function handle(): void {
		$action = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? strtolower( trim( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- compared with the seven names below; the nonce is checked before anything is done
		$uid    = (int) get_current_user_id();
		$pv     = $uid > 0 && self::on( $uid );
		$admin  = ! $pv && in_array( $action, self::ADMIN_ACTIONS, true ) && self::is_account_admin( $uid );
		if ( ! $pv && ! $admin ) {
			wp_send_json_error( array( 'message' => __( 'This is for the Privacy View account only.', 'zorderz' ) ), 403 );
		}
		if ( $pv && ( ! self::open() || ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'filter_output' ) ) ) {
			wp_send_json_error( self::refused(), 403 ); // closed; or without the platform's mask: nothing is served to it
		}
		if ( ! check_ajax_referer( ZRCPT_Receipt::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Reload the page.', 'zorderz' ) ), 403 );
		}
		if ( ! ZRCPT_Receipt::user_can_access( $uid ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do that.', 'zorderz' ) ), 403 );
		}
		$p       = (array) wp_unslash( $_POST );
		$post_id = is_scalar( $p['post_id'] ?? 0 ) ? (int) ( $p['post_id'] ?? 0 ) : 0;
		switch ( $action ) {
			case 'zrcpt_pv_list':
				$res = self::do_list( $uid, $pv );
				break;
			case 'zrcpt_pv_new':
				$res = self::do_new( $uid, self::project_id( $p['project_id'] ?? '' ) );
				break;
			case 'zrcpt_pv_generate':
				$res = self::do_generate( $uid, $p );
				break;
			case 'zrcpt_pv_detail':
				$res = self::do_detail( $uid, $post_id );
				break;
			case 'zrcpt_pv_approve':
				$res = self::do_approve( $uid, $post_id, $p );
				break;
			case 'zrcpt_pv_send':
				$res = self::do_send( $uid, $post_id );
				break;
			case 'zrcpt_pv_remove':
				$res = self::do_remove( $uid, $post_id );
				break;
			default:
				wp_send_json_error( self::refused(), 403 );
				return;
		}
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $pv ? self::clean_text( self::prose( $res->get_error_message() ) ) : $res->get_error_message() ) );
		}
		wp_send_json_success( $pv ? self::code_reply( $action, $res, $uid ) : $res );
	}

	/* ================================================================== the rules */

	/** A Project's id as it was sent, or ''. Text, compared as text: a number made of one names another Project. */
	public static function project_id( $raw ): string {
		$id = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		if ( class_exists( 'Zdz_Ulid' ) && method_exists( 'Zdz_Ulid', 'is_valid' ) ) {
			return Zdz_Ulid::is_valid( $id ) ? $id : '';
		}
		return preg_match( '/\A[A-Za-z0-9_-]{1,64}\z/', $id ) ? $id : '';
	}

	public static function is_test_receipt( int $post_id ): bool {
		return ZRCPT_Receipt::is_test_receipt( $post_id );
	}

	/** Who made it, or 0. */
	public static function made_by( int $post_id ): int {
		return (int) get_post_meta( $post_id, '_created_by', true );
	}

	/**
	 * May $uid open this receipt here? Only a TEST receipt an account in Privacy View made, and only: that account, while
	 * its Project is still a test (a mark taken off closes it at once, its name and street with it; $still_test false is
	 * for removing it), or (when $admin_too) the administrator the account may message.
	 */
	public static function may_open( int $post_id, int $uid, bool $admin_too = false, bool $still_test = true ): bool {
		if ( $uid <= 0 || ! self::is_test_receipt( $post_id ) ) {
			return false;
		}
		$by = self::made_by( $post_id );
		if ( $by <= 0 || ! self::on( $by ) ) {
			return false;
		}
		if ( $by === $uid ) {
			return ! $still_test || self::project_ok( self::project_id( get_post_meta( $post_id, '_zrcpt_test_project', true ) ), $uid );
		}
		return $admin_too && self::is_account_admin( $uid );
	}

	/** May the signed-in account (or $uid) open /receipt/<$path>/, its page and its photos? Only its own test receipt. */
	public static function page_ok( string $path, int $uid = 0 ): bool {
		$uid = $uid > 0 ? $uid : (int) get_current_user_id();
		if ( $uid <= 0 || ! self::open() || ! self::on( $uid ) ) {
			return false;
		}
		$post_id = ZRCPT_Receipt::test_id_for_token( $path );
		return $post_id > 0 && self::may_open( $post_id, $uid );
	}

	/** The business's test mark, which every test customer's name carries. */
	public static function test_mark(): string {
		foreach ( array( 'ZDZ_Privacy_View', 'ZEST_Terms_Note' ) as $c ) {
			if ( class_exists( $c ) && method_exists( $c, 'test_mark' ) ) {
				$m = trim( (string) call_user_func( array( $c, 'test_mark' ) ) );
				if ( '' !== $m ) {
					return $m;
				}
			}
		}
		return __( 'Test Customer', 'zorderz' );
	}

	/** Does this customer's name carry the test mark? No when nothing can say. */
	public static function is_test_name( string $name ): bool {
		if ( '' === trim( $name ) ) {
			return false;
		}
		if ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'is_test_name' ) ) {
			return true === ZDZ_Privacy_View::is_test_name( $name );
		}
		return class_exists( 'ZEST_Terms_Note' ) && method_exists( 'ZEST_Terms_Note', 'is_test' ) && true === ZEST_Terms_Note::is_test( $name );
	}

	/**
	 * Is this Project a test, that $uid may open? Jobs says so (zdz_notes_project, marked_test). While Jobs has no such
	 * answer, a Project the account may read is a test when its customer carries the business's test mark.
	 */
	public static function project_ok( string $pid, int $uid ): bool {
		if ( '' === $pid || $uid <= 0 ) {
			return false;
		}
		try {
			if ( has_filter( 'zdz_notes_project' ) ) {
				$p = apply_filters( 'zdz_notes_project', null, $pid, $uid );
				return is_array( $p ) && true === ( $p['marked_test'] ?? null ) && (string) ( $p['id'] ?? $pid ) === $pid;
			}
			$r = self::project_row( $pid );
			return $r && self::is_test_name( $r['customer'] ) && class_exists( 'Zjob_Project_Visibility' )
				&& method_exists( 'Zjob_Project_Visibility', 'may_view_project' ) && true === Zjob_Project_Visibility::may_view_project( $uid, $r['project'] );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/** A Project as Jobs has it: { code, customer, address, project }, in plain text; array() when it cannot say. */
	public static function project_row( string $pid ): array {
		if ( '' === $pid || ! class_exists( 'Zjob_Project' ) || ! method_exists( 'Zjob_Project', 'get' ) ) {
			return array();
		}
		try {
			$r = Zjob_Project::get( $pid );
		} catch ( \Throwable $e ) {
			$r = null;
		}
		if ( ! is_array( $r ) ) {
			return array();
		}
		$c     = (array) ( $r['customer'] ?? array() );
		$plain = static function ( $v ): string {
			return trim( html_entity_decode( is_scalar( $v ) ? (string) $v : '', ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		};
		$name = $plain( $c['name'] ?? '' );
		return array(
			'code'     => $plain( $r['human_code'] ?? '' ),
			'customer' => '' !== $name ? $name : $plain( $c['business'] ?? '' ),
			'address'  => $plain( $c['address'] ?? '' ),
			'project'  => $r,
		);
	}

	/** The test Projects $uid may use, newest first: { id, code, customer, address }. */
	public static function test_projects( int $uid ): array {
		if ( ! class_exists( 'Zjob_Project' ) || ! method_exists( 'Zjob_Project', 'list_for' ) ) {
			return array();
		}
		try {
			$rows = (array) Zjob_Project::list_for( $uid, array( 'limit' => 200, 'reading' => true ) );
		} catch ( \Throwable $e ) {
			return array();
		}
		$out = array();
		foreach ( $rows as $wi ) {
			$pid = self::project_id( is_array( $wi ) ? ( $wi['id'] ?? '' ) : '' );
			if ( ! self::project_ok( $pid, $uid ) ) {
				continue;
			}
			$out[] = self::project_card( $pid );
			if ( count( $out ) >= self::MAX_PROJECTS ) {
				break;
			}
		}
		return $out;
	}

	private static function project_card( string $pid ): array {
		$r = self::project_row( $pid );
		return array( 'id' => $pid, 'code' => (string) ( $r['code'] ?? '' ), 'customer' => self::test_name( (string) ( $r['customer'] ?? '' ) ), 'address' => (string) ( $r['address'] ?? '' ) );
	}

	/** A test customer's name without the mark in front, for a greeting; '' when the mark is all of it. */
	public static function without_mark( string $name ): string {
		return trim( (string) preg_replace( '/^\s*' . preg_quote( self::test_mark(), '/' ) . '(?![\p{L}\p{N}])\s*/iu', '', $name ) );
	}

	/** The name on a test receipt: it carries the business's test mark, whatever the Project is called. */
	public static function test_name( string $typed ): string {
		$t = trim( $typed );
		if ( self::is_test_name( $t ) ) {
			return $t;
		}
		return trim( self::test_mark() . ' ' . $t );
	}

	/* ================================================================== a test Project's own photos */

	/**
	 * Is this photo tied to test Projects only? Jobs' own rule when it has one (the one the photo server uses for the
	 * account). Until then, from what Receipts itself reads of a photo: every job it was taken for belongs to a Project
	 * whose customer carries the test mark, there is at least one, and it is on no real receipt. Anything else is no.
	 */
	public static function test_only( int $mid ): bool {
		if ( $mid <= 0 ) {
			return false;
		}
		if ( ! array_key_exists( $mid, self::$test_only ) ) {
			try {
				self::$test_only[ $mid ] = class_exists( 'ZJOB_Privacy_View' ) && method_exists( 'ZJOB_Privacy_View', 'real_photo' )
					? true === ZJOB_Privacy_View::real_photo( false, array( 'id' => $mid ) )
					: self::on_test_jobs_only( $mid );
			} catch ( \Throwable $e ) {
				self::$test_only[ $mid ] = false;
			}
		}
		return self::$test_only[ $mid ];
	}

	private static function on_test_jobs_only( int $mid ): bool {
		$rows = self::media_rows( array( $mid ) );
		if ( ! isset( $rows[ $mid ] ) || ! class_exists( 'ZRCPT_Houses' ) ) {
			return false;
		}
		$jobs = self::jobs_of( $rows[ $mid ] );
		foreach ( $jobs as $job ) {
			$row = ZRCPT_Houses::job_row( $job );
			$pid = self::project_id( is_array( $row ) ? ( $row['project_id'] ?? '' ) : '' );
			if ( '' === $pid || ! self::is_test_name( (string) ( self::project_row( $pid )['customer'] ?? '' ) ) ) {
				return false;
			}
		}
		return $jobs && ! isset( ZRCPT_Receipt::get_used_media_index()[ (int) ( $rows[ $mid ]['wp_attachment_id'] ?? 0 ) ] );
	}

	/** The jobs a media row says it was taken for: the camera's job, and an upload made for a job. */
	private static function jobs_of( array $row ): array {
		$p    = ZRCPT_Houses::photo_from_row( $row );
		$jobs = array( (int) $p['job_id'] );
		if ( preg_match( '/\Ajobphoto:(\d+)\z/', (string) $p['source_ref'], $m ) ) {
			$jobs[] = (int) $m[1];
		}
		return array_values( array_unique( array_filter( $jobs ) ) );
	}

	public static function flush_memo(): void {
		self::$test_only = array();
	}

	/** Media-store rows by id, read only: no address is made and no token is written for the account. */
	private static function media_rows( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_unique( array_map( 'intval', $ids ) ) ) );
		if ( ! $ids || ! isset( $wpdb ) ) {
			return array();
		}
		$t   = $wpdb->prefix . ( class_exists( 'ZDZ_User_Media' ) && defined( 'ZDZ_User_Media::TABLE' ) ? ZDZ_User_Media::TABLE : 'zdz_user_media' );
		$out = array();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- the table name is this site's own; only whole numbers are inlined
		foreach ( (array) $wpdb->get_results( "SELECT id, user_id, wp_attachment_id, source_app, source_ref, file_url, captured_at, created_at, gps_lat, gps_lng, meta_json, share_token, updated_at FROM {$t} WHERE id IN (" . implode( ',', $ids ) . ')', ARRAY_A ) as $r ) {
			$out[ (int) $r['id'] ] = $r;
		}
		return $out;
	}

	/** The photos tied to this Project for certain: added to it, or a confirmed photo of one of its jobs. Ids only. */
	private static function tied_photos( string $pid, int $uid ): array {
		$row  = self::project_row( $pid );
		$jobs = $row && method_exists( 'Zjob_Project', 'jobs_for' ) ? (array) Zjob_Project::jobs_for( $pid ) : array();
		$jids = array_values( array_filter( array_map( static function ( $j ) { return is_array( $j ) ? (int) ( $j['id'] ?? 0 ) : 0; }, $jobs ) ) );
		$out  = array();
		if ( $row && class_exists( 'ZJOB_Project_Media' ) && method_exists( 'ZJOB_Project_Media', 'linked' ) ) {
			// asked as the account's administrator: the account itself is tied to nothing, and test_only() decides after
			$viewer = self::admin_id() > 0 ? self::admin_id() : $uid;
			$list   = ZJOB_Project_Media::linked( array( $pid ), $row['project'], $viewer );
			foreach ( (array) ( is_array( $list ) ? ( $list['items'] ?? array() ) : array() ) as $it ) {
				$out[] = (int) ( $it['media_id'] ?? 0 );
			}
		}
		if ( $jids && class_exists( 'ZJOB_Media' ) && method_exists( 'ZJOB_Media', 'for_jobs' ) ) {
			foreach ( (array) ZJOB_Media::for_jobs( $jids, false, 200 ) as $r ) {
				$out[] = (int) ( $r['media_id'] ?? 0 );
			}
		} elseif ( $jids ) {
			if ( class_exists( 'ZJOB_Photos' ) && method_exists( 'ZJOB_Photos', 'for_jobs' ) ) {
				foreach ( (array) ZJOB_Photos::for_jobs( $jobs, array( 'min_confidence' => 'confirmed', 'per_job_limit' => 200 ) ) as $list ) {
					foreach ( (array) $list as $r ) {
						$out[] = (int) ( $r['media_id'] ?? 0 );
					}
				}
			}
			$out = array_merge( $out, self::camera_photos( $jids ) );
		}
		return array_values( array_unique( array_filter( $out ) ) );
	}

	/** Photos the Camera took for one of these jobs (their row carries the job). */
	private static function camera_photos( array $job_ids ): array {
		global $wpdb;
		$out = array();
		$t   = $wpdb->prefix . ( class_exists( 'ZDZ_User_Media' ) && defined( 'ZDZ_User_Media::TABLE' ) ? ZDZ_User_Media::TABLE : 'zdz_user_media' );
		foreach ( array_slice( $job_ids, 0, 20 ) as $job ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the table name is this site's own
			$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, source_ref, meta_json FROM {$t} WHERE media_type = 'photo' AND meta_json LIKE %s ORDER BY id DESC LIMIT 200", '%' . $wpdb->esc_like( '"job_id":' . (int) $job ) . '%' ), ARRAY_A );
			foreach ( $rows as $r ) {
				if ( in_array( (int) $job, self::jobs_of( $r ), true ) ) { // "job_id":12 is also the start of "job_id":123
					$out[] = (int) $r['id'];
				}
			}
		}
		return $out;
	}

	/**
	 * The test Project's own photos that may go on a test receipt, newest first: tied to it for certain, to test Projects
	 * only, a JPEG, PNG or WebP that is on disk.
	 * media_id => { media_id, att_id, url (the file's address), rels (its files inside uploads), captured_at, thumb }.
	 */
	public static function project_photos( string $pid, int $uid ): array {
		if ( ! self::project_ok( $pid, $uid ) ) {
			return array();
		}
		try {
			$mids = array_values( array_filter( self::tied_photos( $pid, $uid ), array( __CLASS__, 'test_only' ) ) );
			$rows = self::media_rows( $mids );
		} catch ( \Throwable $e ) {
			return array(); // a read that fails offers nothing
		}
		$out = array();
		foreach ( $rows as $id => $r ) {
			$one = self::photo_files( $r );
			if ( $one ) {
				$out[ $id ] = $one;
			}
		}
		uasort( $out, static function ( $a, $b ) { return strcmp( $b['captured_at'], $a['captured_at'] ); } );
		return array_slice( $out, 0, 60, true );
	}

	/** One media row's files: the main file's address and every size of it inside uploads; null when it cannot be used. */
	public static function photo_files( array $r ): ?array {
		$env = ZRCPT_Photo_Route::env( '', true );
		if ( ! $env ) {
			return null;
		}
		$att  = (int) ( $r['wp_attachment_id'] ?? 0 );
		$main = $att > 0 ? (string) get_post_meta( $att, '_wp_attached_file', true ) : '';
		$rels = '' !== $main ? array( $main ) : array();
		if ( '' !== $main ) {
			$meta = wp_get_attachment_metadata( $att );
			$dir  = false !== strpos( $main, '/' ) ? substr( $main, 0, (int) strrpos( $main, '/' ) + 1 ) : '';
			if ( is_array( $meta ) ) {
				if ( ! empty( $meta['original_image'] ) && is_string( $meta['original_image'] ) ) {
					$rels[] = $dir . basename( $meta['original_image'] );
				}
				foreach ( (array) ( $meta['sizes'] ?? array() ) as $s ) {
					if ( is_array( $s ) && ! empty( $s['file'] ) && is_string( $s['file'] ) ) {
						$rels[] = $dir . basename( $s['file'] );
					}
				}
			}
		} else {
			$main = ZRCPT_Photo_Route::rel_path( (string) ( $r['file_url'] ?? '' ), $env['hosts'], $env['base_path'] );
			$rels = array( $main );
		}
		if ( ! preg_match( '/\.(?:jpe?g|png|webp)$/i', $main ) || '' === ZRCPT_Photo_Route::disk_path( $main, $env['dir'] ) ) {
			return null;
		}
		$mid   = (int) ( $r['id'] ?? 0 );
		$tok   = (string) ( $r['share_token'] ?? '' );
		$thumb = '';
		if ( strlen( $tok ) >= 24 && class_exists( 'ZDZ_User_Media' ) && method_exists( 'ZDZ_User_Media', 'secure_url' ) ) {
			// a stored token only: secure_url() writes a new one for a row without it, and this account writes nothing
			$thumb = (string) ZDZ_User_Media::secure_url( array( 'id' => $mid, 'share_token' => $tok, 'updated_at' => (string) ( $r['updated_at'] ?? '' ), 'file_url' => '' ), 'thumb' );
		}
		return array(
			'media_id'    => $mid,
			'att_id'      => $att,
			'url'         => ZRCPT_Guards::photo_address( trailingslashit( (string) wp_upload_dir()['baseurl'] ) . $main, home_url( '/' ) ),
			'rels'        => array_values( array_unique( $rels ) ),
			'captured_at' => (string) ( ( $r['captured_at'] ?? '' ) ? $r['captured_at'] : ( $r['created_at'] ?? '' ) ),
			'thumb'       => $thumb,
		);
	}

	/* ================================================================== the day's limits */

	/**
	 * Count one more $what for $uid today: true; false once $max are spent; null when it could not be counted (and then
	 * nothing is done). One step in the options table, as WordPress makes its own upgrade lock: today's row is made once
	 * (INSERT IGNORE), then raised only while it is under $max, so of two requests at once exactly one can take the last.
	 * The rows are never read through get_option() (no cache to go stale), and a new day's first row clears older ones.
	 */
	public static function count_today( int $uid, string $what, int $max ): ?bool {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return null;
		}
		$name = self::count_name( $uid, $what );
		$made = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO `{$wpdb->options}` (`option_name`, `option_value`, `autoload`) VALUES (%s, '0', 'off')", $name ) );
		if ( false === $made ) {
			return null;
		}
		if ( 1 === (int) $made ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM `{$wpdb->options}` WHERE `option_name` LIKE %s AND `option_name` NOT LIKE %s", $wpdb->esc_like( 'zrcpt_pv_n_' ) . '%', '%' . $wpdb->esc_like( '_' . wp_date( 'Ymd' ) ) ) );
		}
		$done = $wpdb->query( $wpdb->prepare( "UPDATE `{$wpdb->options}` SET `option_value` = CAST(`option_value` AS UNSIGNED) + 1 WHERE `option_name` = %s AND CAST(`option_value` AS UNSIGNED) < %d", $name, $max ) );
		return false === $done ? null : 1 === (int) $done;
	}

	/** How many $what are left today (none, when the database cannot say). */
	public static function left_today( int $uid, string $what, int $max ): int {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return 0;
		}
		$n = $wpdb->get_var( $wpdb->prepare( "SELECT `option_value` FROM `{$wpdb->options}` WHERE `option_name` = %s", self::count_name( $uid, $what ) ) );
		return empty( $wpdb->last_error ) ? max( 0, $max - (int) $n ) : 0;
	}

	private static function count_name( int $uid, string $what ): string {
		return 'zrcpt_pv_n_' . preg_replace( '/[^a-z]/', '', strtolower( $what ) ) . '_' . $uid . '_' . wp_date( 'Ymd' );
	}

	/* ================================================================== what the seven do */

	private static function no( string $message ): WP_Error {
		return new WP_Error( 'pv', $message );
	}

	private static function only_own(): WP_Error {
		return self::no( __( 'In Privacy View, only your own test receipts open.', 'zorderz' ) );
	}

	private static function not_test(): WP_Error {
		return self::no( __( 'In Privacy View, a test receipt can be made only from a test Project.', 'zorderz' ) );
	}

	/** The account's own test receipts; for its administrator, every test receipt such an account made. Newest first. */
	public static function do_list( int $uid, bool $pv ): array {
		$args = array(
			'post_type'      => ZRCPT_Receipt::TEST_POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => self::MAX_LIST,
			'orderby'        => 'date',
			'order'          => 'DESC',
			'fields'         => 'ids',
			'no_found_rows'  => true,
		);
		if ( $pv ) {
			$args['meta_query'] = array( array( 'key' => '_created_by', 'value' => (string) $uid ) );
		}
		$rows = array();
		foreach ( (array) ( new WP_Query( $args ) )->posts as $id ) {
			$id = (int) $id;
			if ( ! self::may_open( $id, $uid, true, false ) ) {
				continue;
			}
			if ( $pv && ! self::may_open( $id, $uid ) ) {
				// its Project is no longer a test: nothing of it but that it is there, to remove
				$rows[] = array( 'id' => $id, 'unmarked' => true, 'title' => '', 'date' => '', 'address' => '', 'install_date' => '', 'project_code' => '', 'permalink' => '', 'state' => array(), 'test' => true );
				continue;
			}
			$post   = get_post( $id );
			$rows[] = array(
				'id'           => $id,
				'title'        => (string) get_the_title( $id ),
				'date'         => $post ? (string) mysql2date( 'M j', (string) $post->post_date ) : '',
				'address'      => (string) get_post_meta( $id, '_address_short', true ),
				'install_date' => (string) get_post_meta( $id, '_install_date', true ),
				'project_code' => (string) get_post_meta( $id, '_zrcpt_test_project_code', true ),
				'permalink'    => ZRCPT_Receipt::receipt_share_url( $id ),
				'state'        => ZRCPT_Receipt::get_instance()->get_approval_state( $id ),
				'test'         => true,
			);
		}
		return array( 'tests' => $rows, 'admin' => self::admin_id() > 0, 'left_today' => self::left_today( $uid, 'receipts', self::MAX_PER_DAY ) );
	}

	/** No Project: the test Projects it may use. One: its made-up name and street, and its photos. */
	public static function do_new( int $uid, string $pid ) {
		$left = self::left_today( $uid, 'receipts', self::MAX_PER_DAY );
		if ( '' === $pid ) {
			return array( 'projects' => self::test_projects( $uid ), 'left_today' => $left, 'admin' => self::admin_id() > 0 );
		}
		if ( ! self::project_ok( $pid, $uid ) ) {
			return self::not_test();
		}
		$photos = array();
		$newest = '';
		foreach ( self::project_photos( $pid, $uid ) as $ph ) {
			$photos[] = array( 'media_id' => $ph['media_id'], 'thumb' => $ph['thumb'], 'captured_at' => $ph['captured_at'] );
			$newest   = '' === $newest ? self::date_only( $ph['captured_at'] ) : $newest;
		}
		return array(
			'project'      => self::project_card( $pid ),
			'photos'       => $photos,
			'install_date' => '' !== $newest ? $newest : wp_date( 'Y-m-d' ),
			'max_photos'   => self::MAX_PHOTOS,
			'materials'    => ZRCPT_Grades::choices( ZRCPT_Receipt_Builder::configured_cards() ), // the business's own materials in grades or colours
			'left_today'   => $left,
		);
	}

	/** One test receipt from a test Project. Every check before the count, the count before anything is made. */
	public static function do_generate( int $uid, array $p ) {
		$pid = self::project_id( $p['project_id'] ?? '' );
		if ( ! self::project_ok( $pid, $uid ) ) {
			return self::not_test();
		}
		$units = is_scalar( $p['units'] ?? null ) && preg_match( '/^\s*\d{1,3}\s*$/', (string) $p['units'] ) ? (int) $p['units'] : 0;
		if ( $units < 1 || $units > self::MAX_UNITS ) {
			/* translators: %d: the most a test receipt may say */
			return self::no( sprintf( __( 'Type how many units were done (1 to %d).', 'zorderz' ), self::MAX_UNITS ) );
		}
		$day = is_string( $p['install_date'] ?? null ) ? trim( $p['install_date'] ) : '';
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $day, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return self::no( __( 'Choose the date the work was done.', 'zorderz' ) );
		}
		$colour = is_string( $p['colour'] ?? null ) ? strtolower( trim( $p['colour'] ) ) : '';
		if ( '' !== $colour && ! preg_match( '/^[a-z][a-z0-9 -]{0,30}$/', $colour ) ) {
			return self::no( __( 'Type the color in plain letters, or leave it out.', 'zorderz' ) );
		}
		$picks = ZRCPT_Grades::picks( is_string( $p['material'] ?? null ) ? json_decode( $p['material'], true ) : array(), ZRCPT_Receipt_Builder::configured_cards() );
		if ( null === $picks ) {
			return self::no( __( 'The grades or colors were changed meanwhile. Open the test Project again and pick once more.', 'zorderz' ) );
		}
		$ids = array();
		foreach ( is_array( $p['media_ids'] ?? null ) ? $p['media_ids'] : (array) preg_split( '/[\s,]+/', is_scalar( $p['media_ids'] ?? null ) ? (string) $p['media_ids'] : '' ) as $v ) {
			if ( is_scalar( $v ) && (int) $v > 0 ) {
				$ids[ (int) $v ] = (int) $v;
			}
		}
		if ( ! $ids ) {
			return self::no( __( 'Choose at least one photo of the test Project.', 'zorderz' ) );
		}
		if ( count( $ids ) > self::MAX_PHOTOS ) {
			/* translators: %d: photos */
			return self::no( sprintf( __( 'At most %d photos go on one test receipt.', 'zorderz' ), self::MAX_PHOTOS ) );
		}
		$have   = self::project_photos( $pid, $uid );
		$photos = array();
		foreach ( $ids as $mid ) {
			if ( ! isset( $have[ $mid ] ) ) {
				return self::no( __( 'Only this test Project\'s own photos can go on a test receipt.', 'zorderz' ) ); // said, never quietly dropped
			}
			$photos[] = $have[ $mid ];
		}
		$counted = self::count_today( $uid, 'receipts', self::MAX_PER_DAY );
		if ( true !== $counted ) {
			/* translators: %d: test receipts a day */
			return self::no( null === $counted ? self::not_counted() : sprintf( __( 'At most %d test receipts a day. Try again tomorrow.', 'zorderz' ), self::MAX_PER_DAY ) );
		}
		$card = self::project_card( $pid );
		$res  = ZRCPT_Receipt::get_instance()->test_receipt_build( array(
			'uid'          => $uid,
			'project_id'   => $pid,
			'project_code' => $card['code'],
			'customer'     => $card['customer'],
			'address'      => $card['address'],
			'install_date' => $day,
			'units'        => $units,
			'colour'       => $colour,
			'picks'        => $picks,
			'photos'       => $photos,
		) );
		if ( is_wp_error( $res ) ) {
			error_log( ZRCPT_Receipt_Builder::refusal_line( 'test_receipt', $res, $uid, ZRCPT_VERSION ) );
			return self::no( self::failure_text( $res ) );
		}
		return $res;
	}

	private static function not_counted(): string {
		return __( 'That could not be counted just now, so nothing was done. Try again in a minute.', 'zorderz' );
	}

	/** What the account is told when a test receipt cannot be made: a fixed sentence. The reason is in the site's log. */
	public static function failure_text( WP_Error $e ): string {
		switch ( (string) $e->get_error_code() ) {
			case 'zrcpt_no_photos':
				return __( 'No photo of this test receipt could be read. Choose the photos again.', 'zorderz' );
			case 'zrcpt_no_date':
				return __( 'The date could not be read. Choose it again.', 'zorderz' );
			case 'zrcpt_no_address':
				return __( 'This test Project has no street address, so no test receipt was made. An administrator can add one.', 'zorderz' );
			case 'pv':
				return (string) $e->get_error_message(); // Receipts' own fixed sentences
		}
		return __( 'This test receipt could not be built. The reason is in the site\'s log for your administrator.', 'zorderz' );
	}

	/** Review & Approve's preview of its own test receipt. */
	public static function do_detail( int $uid, int $post_id ) {
		return self::may_open( $post_id, $uid ) ? ZRCPT_Receipt::get_instance()->test_receipt_detail( $post_id ) : self::only_own();
	}

	/** The real approval rule: confirmed, and the hash of the stored page it was shown. */
	public static function do_approve( int $uid, int $post_id, array $p ) {
		if ( ! self::may_open( $post_id, $uid ) ) {
			return self::only_own();
		}
		if ( ! in_array( is_scalar( $p['confirm'] ?? '' ) ? (string) ( $p['confirm'] ?? '' ) : '', array( '1', 'true', 'on', 'yes' ), true ) ) {
			return self::no( __( 'Please confirm you have read and approved the receipt.', 'zorderz' ) );
		}
		$hash = strtolower( (string) preg_replace( '/[^a-f0-9]/i', '', is_scalar( $p['html_hash'] ?? '' ) ? (string) ( $p['html_hash'] ?? '' ) : '' ) );
		return ZRCPT_Receipt::get_instance()->test_receipt_approve( $post_id, $uid, $hash );
	}

	/** To its administrator only: approved, unchanged since, MAX_SENDS a day. */
	public static function do_send( int $uid, int $post_id ) {
		if ( ! self::may_open( $post_id, $uid ) ) {
			return self::only_own();
		}
		$user = self::admin_id() > 0 ? get_userdata( self::admin_id() ) : false;
		$to   = $user ? sanitize_email( (string) ( $user->user_email ?? '' ) ) : '';
		if ( '' === $to || ! is_email( $to ) ) {
			return self::no( __( 'No administrator is chosen for this account yet, so a test receipt has nobody to go to.', 'zorderz' ) );
		}
		$receipts = ZRCPT_Receipt::get_instance();
		$ready    = $receipts->test_receipt_send_ready( $post_id );
		if ( is_wp_error( $ready ) ) {
			return $ready;
		}
		$counted = self::count_today( $uid, 'sends', self::MAX_SENDS );
		if ( true !== $counted ) {
			/* translators: %d: test emails a day */
			return self::no( null === $counted ? self::not_counted() : sprintf( __( 'At most %d test emails a day. Try again tomorrow.', 'zorderz' ), self::MAX_SENDS ) );
		}
		return $receipts->test_receipt_send( $post_id, $uid, $to );
	}

	/** For good. The account's own, or (its administrator) the account's. */
	public static function do_remove( int $uid, int $post_id ) {
		if ( ! self::may_open( $post_id, $uid, true, false ) ) {
			return self::on( $uid ) ? self::only_own() : self::no( __( 'That test receipt is not in the list any more.', 'zorderz' ) );
		}
		return wp_delete_post( $post_id, true ) ? array( 'removed' => true, 'post_id' => $post_id ) : self::no( __( 'The test receipt could not be removed. Try again.', 'zorderz' ) );
	}

	/* ================================================================== what the account is sent */

	/** One reply as the account is sent it. Only known fields leave. */
	public static function code_reply( string $action, $d, int $uid ): array {
		$d    = is_array( $d ) ? $d : array();
		$id   = (int) ( $d['post_id'] ?? 0 );
		$left = (int) ( $d['left_today'] ?? 0 );
		switch ( $action ) {
			case 'zrcpt_pv_list':
				$rows = array();
				foreach ( array_filter( (array) ( $d['tests'] ?? array() ), 'is_array' ) as $r ) {
					$rows[] = array(
						'id'           => (int) ( $r['id'] ?? 0 ),
						'title'        => self::text( $r, 'title' ),
						'date'         => self::text( $r, 'date' ),
						'address'      => self::text( $r, 'address' ),
						'install_date' => self::text( $r, 'install_date' ),
						'project_code' => self::text( $r, 'project_code' ),
						'permalink'    => (string) ( $r['permalink'] ?? '' ),
						'state'        => empty( $r['unmarked'] ) ? self::code_state( (array) ( $r['state'] ?? array() ), (int) ( $r['id'] ?? 0 ), $uid ) : new \stdClass(),
						'unmarked'     => ! empty( $r['unmarked'] ),
						'test'         => true,
					);
				}
				return array( 'tests' => $rows, 'admin' => ! empty( $d['admin'] ), 'left_today' => $left );
			case 'zrcpt_pv_new':
				if ( isset( $d['projects'] ) ) {
					return array( 'projects' => array_map( array( __CLASS__, 'code_project' ), array_values( array_filter( (array) $d['projects'], 'is_array' ) ) ), 'left_today' => $left, 'admin' => ! empty( $d['admin'] ) );
				}
				$photos = array();
				foreach ( array_filter( (array) ( $d['photos'] ?? array() ), 'is_array' ) as $ph ) {
					$photos[] = array( 'media_id' => (int) ( $ph['media_id'] ?? 0 ), 'thumb' => self::proxy_only( (string) ( $ph['thumb'] ?? '' ) ), 'captured_at' => self::date_only( (string) ( $ph['captured_at'] ?? '' ) ) );
				}
				return array(
					'project'      => self::code_project( (array) ( $d['project'] ?? array() ) ),
					'photos'       => $photos,
					'install_date' => self::date_only( (string) ( $d['install_date'] ?? '' ) ),
					'max_photos'   => (int) ( $d['max_photos'] ?? self::MAX_PHOTOS ),
					'materials'    => ZRCPT_Grades::choices( ZRCPT_Receipt_Builder::configured_cards() ), // from the settings again, never from the reply
					'left_today'   => $left,
				);
			case 'zrcpt_pv_generate':
				return array(
					'post_id'      => $id,
					'permalink'    => (string) ( $d['permalink'] ?? '' ),
					'address'      => self::text( $d, 'address' ),
					'install_date' => self::text( $d, 'install_date' ),
					'units_text'        => self::text( $d, 'units_text' ),
					'photo_count'  => (int) ( $d['photo_count'] ?? 0 ),
					'updated'      => false,
					'fb_linked'    => false,
					'fb_error'     => __( 'A test receipt: nothing went to the billing system or the CRM.', 'zorderz' ),
					'state'        => self::code_state( (array) ( $d['state'] ?? array() ), $id, $uid ),
					'left_today'   => self::left_today( $uid, 'receipts', self::MAX_PER_DAY ),
					'test'         => true,
				);
			case 'zrcpt_pv_detail':
				return array(
					'post_id'      => $id,
					'title'        => self::text( $d, 'title' ),
					'address'      => self::text( $d, 'address' ),
					'install_date' => self::text( $d, 'install_date' ),
					'permalink'    => (string) ( $d['permalink'] ?? '' ),
					'html'         => '', // the stored page carries the photos' own addresses; the account approves by html_hash
					'display_html' => (string) ( $d['display_html'] ?? '' ),
					'html_hash'    => (string) ( $d['html_hash'] ?? '' ),
					'photos'       => array(),
					'photo_raw'    => new \stdClass(),
					'state'        => self::code_state( (array) ( $d['state'] ?? array() ), $id, $uid ),
					'test'         => true,
				);
			case 'zrcpt_pv_approve':
			case 'zrcpt_pv_send':
				return array( 'message' => self::text( $d, 'message' ), 'state' => self::code_state( (array) ( $d['state'] ?? array() ), $id, $uid ) );
			case 'zrcpt_pv_remove':
				return array( 'removed' => ! empty( $d['removed'] ), 'post_id' => $id );
		}
		return array();
	}

	private static function text( array $d, string $k ): string {
		return self::clean_text( is_scalar( $d[ $k ] ?? '' ) ? (string) ( $d[ $k ] ?? '' ) : '' );
	}

	private static function code_project( array $p ): array {
		return array( 'id' => self::project_id( $p['id'] ?? '' ), 'code' => self::text( $p, 'code' ), 'customer' => self::text( $p, 'customer' ), 'address' => self::text( $p, 'address' ) );
	}

	/** A receipt's state as the account sees it: it can be sent once an administrator is chosen; no name, no address. */
	public static function code_state( array $st, int $post_id, int $uid ): array {
		$approved = ! empty( $st['approved'] );
		$mine     = $approved && $post_id > 0 && $uid === (int) get_post_meta( $post_id, '_approved_by_user_id', true );
		return array(
			'approved'       => $approved,
			'approved_at'    => (string) ( $st['approved_at'] ?? '' ),
			'approved_by'    => $approved ? ( $mine ? __( 'You', 'zorderz' ) : __( 'Staff', 'zorderz' ) ) : '',
			'approved_by_me' => $mine,
			'sent'           => ! empty( $st['sent'] ),
			'sent_at'        => (string) ( $st['sent_at'] ?? '' ),
			'sent_to'        => ! empty( $st['sent'] ) ? __( 'your administrator', 'zorderz' ) : '',
			'prev_sent_at'   => (string) ( $st['prev_sent_at'] ?? '' ),
			'can_send'       => self::admin_id() > 0,
		);
	}

	/** A photo address the account may be handed: the photo server's, never a file's own. */
	private static function proxy_only( string $u ): string {
		return false !== strpos( $u, 'zdz_media=' ) && false === stripos( $u, self::uploads_path() ) ? $u : '';
	}

	private static function date_only( string $s ): string {
		return preg_match( '/^(\d{4}-\d{2}-\d{2})/', $s, $m ) ? $m[1] : '';
	}

	private static function uploads_path(): string {
		$path = trim( (string) wp_parse_url( (string) ( wp_upload_dir()['baseurl'] ?? '' ), PHP_URL_PATH ), '/' );
		return '' !== $path ? '/' . $path : '/wp-content/uploads';
	}

	/**
	 * A free text the account is sent never carries a file's address: any address under the uploads folder becomes
	 * "[photo address]" and an inline image "[image]", also when it is written in %-escapes (up to three times over).
	 * Text only: a page goes through the platform's no_uploads() (account_page()).
	 */
	public static function clean_text( string $s ): string {
		if ( '' === $s ) {
			return $s;
		}
		$addr = '#(?:(?:https?:)?//[A-Za-z0-9.\-]+(?::\d+)?)?' . preg_quote( self::uploads_path(), '#' ) . '/[^\s"\'<>()]*#i';
		$out  = self::clean_once( $s, $addr );
		$cur  = $out;
		for ( $i = 0; null !== $cur && $i < 3; $i++ ) {
			$dec = rawurldecode( $cur );
			if ( $dec === $cur ) {
				break;
			}
			$cur = self::clean_once( $dec, $addr );
			if ( null === $cur || $cur !== $dec ) {
				$out = $cur; // decoding showed one: the decoded text, cleaned, is what is sent
			}
		}
		return is_string( $out ) ? $out : __( 'Hidden in Privacy View', 'zorderz' );
	}

	/** One pass: uploads addresses, then inline images. null when a pattern could not run. */
	private static function clean_once( string $s, string $addr ): ?string {
		$out = preg_replace( $addr, '[photo address]', $s );
		$out = is_string( $out ) ? preg_replace( self::DATA_URL, '[image]', $out ) : null;
		return is_string( $out ) ? $out : null;
	}

	/** The platform's pass for sentences; if it cannot run, nothing of the words leaves. */
	public static function prose( string $s ): string {
		if ( '' === trim( $s ) ) {
			return $s;
		}
		try {
			if ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'mask_prose' ) ) {
				return (string) ZDZ_Privacy_View::mask_prose( $s );
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // closed, below
		}
		return __( 'Hidden in Privacy View', 'zorderz' );
	}

	/** The words test-receipts.js shows. {n} and {max} are numbers the script fills in. */
	public static function words(): array {
		$units = ZRCPT_Receipt::units_word( zrcpt_receipt_item_tag() );
		return array(
			'test'         => __( 'Test', 'zorderz' ),
			'make'         => __( 'Make a test receipt', 'zorderz' ),
			'about'        => __( 'From a test Project. It is built like a real receipt. Nothing goes to the billing system, the CRM or a customer; Send goes only to your administrator.', 'zorderz' ),
			'loading'      => __( 'Loading…', 'zorderz' ),
			'projects'     => __( 'Test Projects', 'zorderz' ),
			/* translators: %s: the words every test customer's name starts with */
			'no_projects'  => sprintf( __( 'There is no test Project yet. An administrator makes one with a customer called "%s …".', 'zorderz' ), self::test_mark() ),
			'no_admin'     => __( 'No administrator is chosen for this account yet: a test receipt can be made, but not sent.', 'zorderz' ),
			/* translators: {n} and {max} are numbers */
			'left'         => __( '{n} of {max} test receipts left today.', 'zorderz' ),
			/* translators: {max} is a number */
			'photos'       => __( 'Photos (tap one to leave it out; at most {max})', 'zorderz' ),
			/* translators: {n} is a number */
			'photo'        => __( 'Photo {n}', 'zorderz' ),
			'no_photos'    => __( 'This test Project has no photo that can go on a receipt yet. Take one with the Camera on one of its jobs.', 'zorderz' ),
			'date'         => __( 'Date of the work', 'zorderz' ),
			/* translators: %s: the business's unit word, plural, for example "lamps" */
			'units'        => sprintf( __( 'How many %s', 'zorderz' ), $units ),
			'colour'       => __( 'Material color (optional)', 'zorderz' ),
			'pick_grade'   => __( 'Grade', 'zorderz' ),
			'pick_also'    => __( 'Another grade on the same job', 'zorderz' ),
			'pick_colour'  => __( 'Color', 'zorderz' ),
			'pick_auto'    => __( 'Auto', 'zorderz' ),
			'pick_none'    => __( 'None', 'zorderz' ),
			'go'           => __( 'Make the test receipt', 'zorderz' ),
			'need_photo'   => __( 'Choose at least one photo.', 'zorderz' ),
			'need_date'    => __( 'Choose the date the work was done.', 'zorderz' ),
			/* translators: %s: the business's unit word, plural; {max} is a number */
			'need_units'   => sprintf( __( 'Type how many %s were done (1 to {max}).', 'zorderz' ), $units ),
			'made'         => __( 'Test receipt made', 'zorderz' ),
			'next'         => __( 'Nothing was emailed. Review and approve it, then send it to your administrator.', 'zorderz' ),
			'maybe'        => __( 'The connection was lost. The test receipt may still have been made: look in History before trying again.', 'zorderz' ),
			'no_answer'    => __( 'That did not work. Try again in a minute.', 'zorderz' ),
			'offline'      => __( 'The connection was lost. Try again.', 'zorderz' ),
			'none'         => __( 'No test receipts yet.', 'zorderz' ),
			'needs'        => __( 'Needs approval', 'zorderz' ),
			'approved'     => __( 'Approved', 'zorderz' ),
			'sent'         => __( 'Sent to your administrator', 'zorderz' ),
			'sent_you'     => __( 'Sent to you', 'zorderz' ),
			'review'       => __( 'Review and approve', 'zorderz' ),
			'send'         => __( 'Send to your administrator', 'zorderz' ),
			'view'         => __( 'View', 'zorderz' ),
			'remove'       => __( 'Remove', 'zorderz' ),
			'sure'         => __( 'Remove for good?', 'zorderz' ),
			'still'        => __( 'The connection was lost: it is still there.', 'zorderz' ),
			'unmarked'     => __( 'A test receipt', 'zorderz' ),
			'unmarked_why' => __( 'Its Project is no longer a test, so it does not open. Remove it.', 'zorderz' ),
			'admin_title'  => __( 'Test receipts (Privacy View account)', 'zorderz' ),
			'admin_about'  => __( 'Made in Privacy View from test Projects. Never counted, and never sent to a customer.', 'zorderz' ),
		);
	}

	/* ================================================================== a test receipt's page and photos */

	/**
	 * The files inside uploads a test receipt may show: its recorded photos, each still on test Projects only, with every
	 * size WordPress keeps of it. What the page itself names is not trusted for this.
	 */
	public static function allowed_rels( int $post_id ): array {
		$out = array();
		foreach ( (array) get_post_meta( $post_id, '_zrcpt_test_media', true ) as $m ) {
			if ( is_array( $m ) && self::test_only( (int) ( $m['media_id'] ?? 0 ) ) ) {
				foreach ( (array) ( $m['rels'] ?? array() ) as $rel ) {
					if ( is_string( $rel ) && '' !== $rel ) {
						$out[ $rel ] = true;
					}
				}
			}
		}
		return array_map( 'strval', array_keys( $out ) );
	}

	/** The photo route for this receipt, routing exactly its allowed files (null when there are none). */
	public static function account_env( int $post_id ): ?array {
		$rels = self::allowed_rels( $post_id );
		$env  = ZRCPT_Photo_Route::env( null, true );
		$key  = ZRCPT_Receipt::photo_key( $post_id );
		if ( ! $env || ! $rels || '' === $key ) {
			return null;
		}
		$env['key']     = $key;
		$env['pattern'] = '#^(?:' . implode( '|', array_map( static function ( $r ) { return preg_quote( $r, '#' ); }, $rels ) ) . ')$#';
		return $env;
	}

	/** The page with each allowed photo through the receipt's own link. */
	private static function routed_page( int $post_id, string $html ): string {
		$base = ZRCPT_Receipt::receipt_share_url( $post_id );
		return '' === $base ? $html : (string) ZRCPT_Photo_Route::rewrite( $html, $base, self::account_env( $post_id ) )[0];
	}

	/**
	 * The account's page of its test receipt: every allowed photo through the receipt's link, every other uploads address
	 * taken out by the platform, every inline image taken out (its bytes could carry a location), and the TEST line. ''
	 * when the platform cannot take them out.
	 */
	public static function account_page( int $post_id, string $html ): string {
		if ( '' === $html || ! class_exists( 'ZDZ_Privacy_View' ) || ! method_exists( 'ZDZ_Privacy_View', 'no_uploads' ) ) {
			return '';
		}
		try {
			$out  = (string) ZDZ_Privacy_View::no_uploads( self::routed_page( $post_id, $html ) );
			$gone = method_exists( 'ZDZ_Privacy_View', 'gone_url' ) ? (string) ZDZ_Privacy_View::gone_url() : '';
			$out  = self::no_inline_images( $out, $gone );
		} catch ( \Throwable $e ) {
			return '';
		}
		return null !== $out ? $out . self::test_banner() : '';
	}

	/**
	 * A test receipt's page for anyone else with its link: the same photos only (its recorded ones, each through its link),
	 * every other uploads address taken out when the platform can, and the TEST line.
	 */
	public static function test_page( int $post_id, string $html ): string {
		if ( '' === $html ) {
			return $html;
		}
		$out = self::routed_page( $post_id, $html );
		try {
			if ( class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'no_uploads' ) ) {
				$out = (string) ZDZ_Privacy_View::no_uploads( $out );
			}
		} catch ( \Throwable $e ) {
			unset( $e ); // the routed page as it is: this viewer is not the account
		}
		return $out . self::test_banner();
	}

	/**
	 * Every inline image taken out of the account's page, whatever its header and however its bytes are written:
	 *   - an attribute a browser loads (src, srcset, href, style, ...) that holds one, read the way the browser reads it
	 *     (entities; for an address no tabs or line breaks anywhere; for CSS its escapes and line continuations), is
	 *     replaced whole (a style attribute is dropped), so no byte of it stays;
	 *   - a <style> block has its plain inline addresses replaced; one that still holds an address spelled another way is
	 *     emptied (".data:hover" is a selector and 'content:"Data: "' is words: only "data:" where an address starts and
	 *     goes on as one counts);
	 *   - anything else by DATA_URL; and a last look at the whole page, read as a browser reads an address, sends nothing
	 *     if one is still there.
	 * The escapes are decoded only to judge, never written back. null when a pattern cannot run: nothing is sent.
	 */
	private static function no_inline_images( string $html, string $gone ): ?string {
		// the platform's own grey stand-in is a data: address when it cannot name its file: a drawn rectangle, so it stays
		$safe  = array_values( array_filter( array( $gone, defined( 'ZDZ_Privacy_View::UPLOAD_GONE' ) ? (string) constant( 'ZDZ_Privacy_View::UPLOAD_GONE' ) : '' ) ) );
		$holds = static function ( string $v, bool $css ) use ( $safe ): bool {
			$v = str_replace( $safe, '', html_entity_decode( $v, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( $css ) {
				$v = preg_replace( '/\\\\(?:\r\n|[\n\r\f])/', '', $v ); // a line continuation joins
				$v = is_string( $v ) ? preg_replace_callback( '/\\\\([0-9a-fA-F]{1,6})(?:\r\n|[ \t\r\n\f])?|\\\\(.)/s', static function ( $m ) {
					if ( isset( $m[1] ) && '' !== $m[1] ) {
						$cp = (int) hexdec( $m[1] );
						return $cp > 0 && $cp < 0x80 ? chr( $cp ) : '?'; // only ASCII can spell "data:"
					}
					return $m[2];
				}, $v ) : null;
			}
			$v = is_string( $v ) ? preg_replace( '/[\t\n\r]+/', '', $v ) : null;
			return ! is_string( $v ) || 1 === preg_match( self::DATA_START, $v );
		};
		$plain = static function ( $m ) use ( $safe, $gone ) {
			return in_array( $m[0], $safe, true ) ? $m[0] : $gone;
		};
		$out = preg_replace_callback( '#(\s)([a-zA-Z_:][-a-zA-Z0-9_:.]*)(\s*=\s*)("[^"]*"|\'[^\']*\')#', static function ( $m ) use ( $holds, $gone ) {
			$name = strtolower( $m[2] );
			$css  = 'style' === $name;
			if ( ! in_array( $name, self::URL_ATTRS, true ) || ! $holds( (string) substr( $m[4], 1, -1 ), $css ) ) {
				return $m[0];
			}
			return $css ? $m[1] : $m[1] . $m[2] . $m[3] . '"' . htmlspecialchars( $gone, ENT_QUOTES, 'UTF-8' ) . '"';
		}, $html );
		$out = is_string( $out ) ? preg_replace_callback( '#(<style\b[^>]*>)(.*?)(</style\s*>)#is', static function ( $m ) use ( $holds, $plain ) {
			$css = preg_replace_callback( self::DATA_URL, $plain, $m[2] );
			return ! is_string( $css ) || $holds( $css, true ) ? $m[1] . $m[3] : $m[1] . $css . $m[3];
		}, $out ) : null;
		$out = is_string( $out ) ? preg_replace_callback( self::DATA_URL, $plain, $out ) : null;
		if ( ! is_string( $out ) ) {
			return null;
		}
		$dec = str_replace( $safe, '', html_entity_decode( $out, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$dec = (string) preg_replace( '/[\t\n\r]+/', '', $dec );
		return 1 === preg_match( self::DATA_URL, $dec ) ? null : $out;
	}

	/** Receipts' own TEST line on every test receipt as it is shown, never stored, so its approval is untouched. */
	public static function test_banner(): string {
		return "\n" . '<style>body{padding-top:56px}</style><div class="zrcpt-test-banner" role="note" style="position:fixed;top:0;left:0;right:0;z-index:2147483001;margin:0;padding:8px 14px;background:#1d2327;color:#ffffff;'
			. 'font:700 14px/1.35 system-ui,-apple-system,\'Segoe UI\',Roboto,sans-serif;text-align:center;">'
			. esc_html__( 'TEST RECEIPT, made in Privacy View from a test Project. It is not a customer\'s receipt.', 'zorderz' ) . '</div>' . "\n";
	}

	/** One allowed photo of the account's own test receipt, for ?photo=<id>: its file on disk, or ''. */
	public static function account_photo_file( string $path, string $id, int $uid ): string {
		$post_id = ZRCPT_Receipt::test_id_for_token( $path );
		$id      = strtolower( trim( $id ) );
		if ( ! $post_id || ! preg_match( '/^[a-f0-9]{16}$/', $id ) || ! self::open() || ! self::may_open( $post_id, $uid ) ) {
			return '';
		}
		return (string) ( ZRCPT_Photo_Route::files( (string) get_post_meta( $post_id, '_receipt_html', true ), self::account_env( $post_id ) )[ $id ] ?? '' );
	}

	/** The small 404 and exit: every buffer ended, a fixed line, nothing of the page or its template. */
	public static function plain_404(): void {
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		status_header( 404 );
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8', true );
		header( 'X-Robots-Tag: noindex', true );
		echo esc_html__( 'Not found.', 'zorderz' );
		exit;
	}

	/** The photo drawn again from its pixels as the answer, and exit; the small 404 when it cannot be. */
	public static function send_redrawn( string $file ): void {
		$bytes = '';
		if ( '' !== $file && class_exists( 'ZDZ_Privacy_View' ) && method_exists( 'ZDZ_Privacy_View', 'clean_image' ) ) {
			$mime = ZRCPT_Photo_Route::type_of( $file );
			try {
				$bytes = in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ? (string) ZDZ_Privacy_View::clean_image( $file, $mime ) : '';
			} catch ( \Throwable $e ) {
				$bytes = '';
			}
		}
		if ( '' === $bytes ) {
			self::plain_404();
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean(); // a picture: never through the text filter
		}
		status_header( 200 );
		header( 'Content-Type: image/jpeg', true );
		header( 'Content-Disposition: inline; filename="photo.jpg"', true );
		header( 'Content-Length: ' . strlen( $bytes ), true );
		header( 'Cache-Control: private, no-store', true );
		header( 'X-Content-Type-Options: nosniff', true );
		header( 'X-Robots-Tag: noindex, nofollow', true );
		header( 'Referrer-Policy: no-referrer', true );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a JPEG the platform drew from pixels alone
		exit;
	}

	/**
	 * Before the account's page is printed: end every output buffer above the platform's filter and keep the filter, so the
	 * page still passes the mask on the way out. False (and nothing is printed) when the filter is not there.
	 */
	public static function keep_net_only(): bool {
		for ( $i = 0; $i < 32 && ob_get_level() > 0; $i++ ) {
			$h = ob_list_handlers();
			if ( self::NET_HANDLER === (string) end( $h ) ) {
				ob_clean(); // what an earlier hook wrote into the filter's buffer is dropped
				return true;
			}
			ob_end_clean();
		}
		return false;
	}
}
