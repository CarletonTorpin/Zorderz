<?php
/**
 * ZANA_Shared_Device: the chat on the shared device: a tablet on the shop floor with an account of its own, used by
 * everybody and no person.
 *
 * As it ships that device has no chat at all: no tile, no Chat tab, no row in the ask bar, and every door of the chat is
 * closed to it. An administrator may let it ask (Zorderz → Chat, "The shared device may ask questions"; an Identity Pack:
 * rules.yml `chat.shared_device`). Then it is answered from FOUR SOURCES AND NO OTHER, whatever else the chat can do for a
 * person or learns to do later:
 *
 *   1. the price of one item          ZANA_Price_Route, by rule, from the published price book, as any customer is quoted;
 *                                     never while Estimates hides prices (blind pricing)
 *   2. a page of the business's own website   ZANA_Page_Nav, by rule
 *   3. how many                       ZANA_Shop_Counts: jobs, customers, estimates, and leads, by month, weekday, town, postal
 *                                     code, product line, and lead source
 *   4. how things are done            the business's facts for everybody (never the ones about people) and the Knowledge
 *                                     documents for all employees, as the model's reading
 *
 * WHAT IT NEVER GETS, said by the instructions and made sure of here: any other amount of money, a percentage of the
 * business, a figure of one person, a customer's name, address, phone, or email, the calendar, mail, messages, pay, a
 * Project, an estimate or invoice, a file or a link to one, the web, deep research, anything that writes, anything remembered
 * about a person, or somebody else's chat. None of it is taken out of an answer that had it: nothing outside the list is ever
 * read for one. What the model writes is cleaned on top (shown()): cards, buttons, links to documents, and amounts go, and a
 * detail that was coded on the way to the model stays unsaid unless it was typed here (ZANA_LLM_Client::decode_only()).
 *
 * THE DOORS. OPEN lists the requests it may make; every other one under the chat's address is refused before its own check
 * runs (gate_rest(), gate_ajax()), also one that is added later. The Ai router takes no call for it but the one bounded
 * kind, and only while the setting is on (ZDZ_Core_LLM::may_serve_shared_device()).
 *
 * ONE CHAT, WIPED EACH DAY. The device has one chat at a time, and every question goes on in it. "New chat" deletes it; so
 * does the clock, 24 hours after it was begun, however much it is used, on the next touch or by the daily job. An administrator's Demo Mode runs as the
 * same account: its chat and the device's own are kept apart (column `demo_of`), and neither can read or wipe the other's.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Shared_Device {

	const OPTION       = 'zana_shared_device_chat';       // '1': it may ask; as it ships it may not
	const STARTERS_OPT = 'zana_shared_device_starters';   // its own starter questions, one a line; empty: Core's
	const MODEL_OPT    = 'zana_shared_device_model';      // which model answers there, one of MODELS
	const MODELS       = array( 'same', 'quick', 'quick_high' );
	const CRON         = 'zana_shared_device_wipe';
	const LIFE_S       = 86400;                           // from the moment a chat was begun
	const BUDGET_S     = 60;                              // an answer comes in the request that asked for it

	/** Every request it may make, after "/analytics/", with its method. Whatever is not here is refused. */
	const OPEN = '#^(?:POST chat|GET sessions|GET session/\d+|GET starters|POST shared-device/clear)$#D';

	/** The kinds of facts it may be told: the ones about people are not among them. */
	const FACTS = array( 'business', 'products', 'conventions', 'do_not' );

	/** Knowledge documents read for one question. */
	const DOCS = 6;

	/** @var callable|null tests: the time; and what Knowledge says of a question: fn( string $question, int $uid ): string */
	public static $now       = null;
	public static $knowledge = null;

	public static function init(): void {
		add_filter( 'zdz_withheld_apps', array( __CLASS__, 'withheld' ), 10, 3 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'gate_rest' ), 0, 3 );
		add_action( 'admin_init', array( __CLASS__, 'gate_ajax' ), 0 );
		add_action( self::CRON, array( __CLASS__, 'wipe_old' ) );
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'switched' ), 10, 0 );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'switched' ), 10, 0 );
		add_action( 'delete_option_' . self::OPTION, array( __CLASS__, 'switched' ), 10, 0 );
		if ( ( is_admin() || wp_doing_cron() ) && self::on() && ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON );
		}
	}

	private static function now(): int {
		return is_callable( self::$now ) ? (int) call_user_func( self::$now ) : time();
	}

	/* ─────────────────────────── who, and whether ─────────────────────────── */

	/** Did an administrator let the shared device ask? */
	public static function on(): bool {
		return '1' === (string) get_option( self::OPTION, '0' );
	}

	/** Which model answers there: 'same' (everybody's), 'quick', or 'quick_high' (the quick model, thinking longer). */
	public static function model(): string {
		return self::sanitize_model( get_option( self::MODEL_OPT, 'same' ) );
	}

	public static function sanitize_model( $v ): string {
		return is_string( $v ) && in_array( $v, self::MODELS, true ) ? $v : 'same';
	}

	/** @return array<string,string> the choices, in words */
	public static function model_labels(): array {
		return array(
			'same'       => __( 'The same model as everybody\'s chat', 'zorderz' ),
			'quick'      => __( 'The quick model', 'zorderz' ),
			'quick_high' => __( 'The quick model, thinking longer before it answers', 'zorderz' ),
		);
	}

	/** The same for the Ai router (its rule 20). Without a quick model of its own that has a price, the device is answered as before. */
	public static function call_options(): array {
		$m = self::model();
		if ( 'same' === $m || ! self::has_quick_model() ) {
			return array();
		}
		return array( 'slot' => 'quick' ) + ( 'quick_high' === $m ? array( 'effort' => 'high' ) : array() );
	}

	/** Is there a quick model that is another one than everybody's, and may it be asked (it has a price)? */
	public static function has_quick_model(): bool {
		$m = class_exists( 'ZDZ_Core_LLM' ) ? ZDZ_Core_LLM::models() : array();
		$q = (string) ( $m['quick'] ?? '' );
		return '' !== $q && $q !== ( $m['primary'] ?? '' ) && null !== ZDZ_Core_LLM::prices_for( $q );
	}

	/** Is this account the shared device? */
	public static function is( int $uid ): bool {
		return $uid > 0 && ZANA_LLM_Client::is_shared_device( $uid );
	}

	/** Is this account answered here? The shared device, while it may ask; never one in Privacy View. */
	public static function serves( int $uid ): bool {
		return self::on() && self::is( $uid )
			&& ! ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) )
			&& ! ( class_exists( 'ZANA_Agg_Lane' ) && ZANA_Agg_Lane::floor( $uid ) );
	}

	/** Filter zdz_withheld_apps: the chat's tile, tab, and row in the ask bar are not there while it would only refuse. */
	public static function withheld( $apps, $uid = 0, $role = '' ) {
		$apps   = is_array( $apps ) ? $apps : array();
		$shared = (int) $uid > 0 ? self::is( (int) $uid ) : ( class_exists( 'ZDZ_User_Roles' ) && ZDZ_User_Roles::SHARED_DEVICE_ROLE === $role );
		if ( $shared && ( (int) $uid > 0 ? ! self::serves( (int) $uid ) : ! self::on() ) ) {
			$apps[] = ZANA_APP_ID;
		}
		return $apps;
	}

	/** What a closed door says. */
	public static function closed(): string {
		return __( 'That is not available on the shared device.', 'zorderz' );
	}

	/* ─────────────────────────── the doors ─────────────────────────── */

	public static function routes(): void {
		register_rest_route( ZDZ_REST_NS, '/analytics/shared-device/clear', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_clear' ),
			'permission_callback' => static function () { return ZANA_REST::can_access() && self::serves( (int) get_current_user_id() ); },
		) );
	}

	/** "New chat": what was said on the device is deleted before the next person asks. */
	public static function rest_clear() {
		return rest_ensure_response( array( 'cleared' => self::wipe( (int) get_current_user_id() ) ) );
	}

	/** May the shared device make this request? $path: what stands after "/analytics/". */
	public static function allows( string $method, string $path ): bool {
		return 1 === preg_match( self::OPEN, strtoupper( $method ) . ' ' . strtolower( trim( $path, '/' ) ) );
	}

	/** Every other route of the chat is closed to the shared device. WordPress finds a route in any case, so the address is read in any. */
	public static function gate_rest( $response, $handler, $request ) {
		$route = is_object( $request ) && method_exists( $request, 'get_route' ) ? strtolower( (string) $request->get_route() ) : '';
		$base  = strtolower( '/' . ZDZ_REST_NS . '/analytics' );
		$uid   = (int) get_current_user_id();
		if ( 0 !== strpos( $route, $base ) || ! self::is( $uid ) ) {
			return $response;
		}
		$method = method_exists( $request, 'get_method' ) ? (string) $request->get_method() : '';
		return self::serves( $uid ) && self::allows( $method, (string) substr( $route, strlen( $base ) ) ) ? $response : new WP_Error( 'zana_shared_device', self::closed(), array( 'status' => 403 ) );
	}

	public static function gate_ajax(): void {
		$a = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';   // phpcs:ignore WordPress.Security.NonceVerification -- only refuses; the action checks its own nonce
		if ( self::closes_action( $a ) ) {
			if ( wp_doing_ajax() ) {
				wp_send_json_error( array( 'message' => self::closed() ), 403 );
			}
			wp_die( esc_html( self::closed() ), '', array( 'response' => 403 ) );
		}
	}

	/** Its page asks over REST only: no action of the chat's own is open to it, on admin-ajax or admin-post. */
	public static function closes_action( string $action ): bool {
		return 0 === strpos( $action, 'zana_' ) && self::is( (int) get_current_user_id() );
	}

	/* ─────────────────────────── its one chat ─────────────────────────── */

	/** Whose chat this is: 0 for the device itself, else the administrator whose Demo Mode is running. */
	public static function demo_of(): int {
		if ( ! class_exists( 'ZDZ_Kiosk_Demo' ) || ! method_exists( 'ZDZ_Kiosk_Demo', 'is_active' ) || ! ZDZ_Kiosk_Demo::is_active() ) {
			return 0;
		}
		return max( 1, method_exists( 'ZDZ_Kiosk_Demo', 'get_real_user_id_public' ) ? (int) ZDZ_Kiosk_Demo::get_real_user_id_public() : 1 );
	}

	/** The newest chat here: { id, title, updated_at, created_at }, or null. One that is a day old is wiped and is null. */
	public static function chat( int $uid ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the values are bound
		$r = $wpdb->get_row( $wpdb->prepare( 'SELECT id, title, updated_at, created_at FROM ' . ZANA_DB::sessions_table() . ' WHERE user_id = %d AND demo_of = %d ORDER BY id DESC LIMIT 1', $uid, self::demo_of() ), ARRAY_A );
		if ( ! is_array( $r ) ) {
			return null;
		}
		if ( (string) $r['created_at'] <= self::cutoff() ) {
			self::wipe( $uid );
			return null;
		}
		return $r;
	}

	/** May the page read this chat? Only the one that is open here. */
	public static function may_open( int $uid, int $session_id ): bool {
		$c = $session_id > 0 ? self::chat( $uid ) : null;
		return null !== $c && (int) $c['id'] === $session_id;
	}

	/** A new chat begun in Demo Mode is marked as that administrator's. */
	public static function begun( int $session_id ): void {
		global $wpdb;
		$demo = self::demo_of();
		if ( $demo > 0 ) {
			$wpdb->update( ZANA_DB::sessions_table(), array( 'demo_of' => $demo ), array( 'id' => $session_id ), array( '%d' ), array( '%d' ) );
		}
	}

	/** Site time, as the chats keep it. */
	private static function cutoff(): string {
		return (string) wp_date( 'Y-m-d H:i:s', self::now() - self::LIFE_S );
	}

	/** Delete what was said here (this device's, or this Demo Mode's): how many chats went. */
	public static function wipe( int $uid ): int {
		global $wpdb;
		if ( ! self::is( $uid ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the values are bound
		$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . ZANA_DB::sessions_table() . ' WHERE user_id = %d AND demo_of = %d', $uid, self::demo_of() ) ) );
		return self::delete( $uid, $ids );
	}

	private static function delete( int $uid, array $ids ): int {
		$n = 0;
		foreach ( array_chunk( $ids, ZANA_Chat_List::DELETE_MAX ) as $some ) {
			$n += count( ZANA_Chat_List::delete( $uid, $some ) );
		}
		return $n;
	}

	/** The daily job, for a device nobody touched: every chat of a shared device that was begun a day ago. With $all, every one. */
	public static function wipe_old( $all = false ): int {
		global $wpdb;
		$all = true === $all;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the value is bound
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, user_id FROM ' . ZANA_DB::sessions_table() . ' WHERE created_at <= %s', $all ? '9999-12-31 00:00:00' : self::cutoff() ), ARRAY_A );
		$by   = array();
		foreach ( $rows as $r ) {
			$by[ (int) $r['user_id'] ][] = (int) $r['id'];
		}
		$n = 0;
		foreach ( $by as $uid => $ids ) {
			$n += self::is( (int) $uid ) ? self::delete( (int) $uid, $ids ) : 0;
		}
		return $n;
	}

	/** The setting was changed. Off: what was said there goes at once, and the daily job stops. */
	public static function switched(): void {
		if ( ! self::on() ) {
			self::wipe_old( true );
			wp_clear_scheduled_hook( self::CRON );
		}
	}

	/* ─────────────────────────── starter questions ─────────────────────────── */

	/** Core's questions: each is answered from one of the four sources, and none asks for money or a name. */
	public static function default_starters(): array {
		return array(
			__( 'How many jobs did we do this month?', 'zorderz' ),
			__( 'How many jobs have we done so far this year?', 'zorderz' ),
			__( 'Is this month busier than last month?', 'zorderz' ),
			__( 'What was our busiest month this year?', 'zorderz' ),
			__( 'Which day of the week do we get the most jobs?', 'zorderz' ),
			__( 'Which town keeps us busiest?', 'zorderz' ),
			/* translators: %s: what the business calls a postal code */
			sprintf( __( 'Which %s has the most jobs this year?', 'zorderz' ), class_exists( 'ZDZ_Business_Profile' ) ? ZDZ_Business_Profile::postcode_word() : 'postal code' ),
			__( 'What do we make or do most often?', 'zorderz' ),
			__( 'How many new customers did we get this month?', 'zorderz' ),
			__( 'How many repeat customers do we have?', 'zorderz' ),
			__( 'How many estimates did we write this month?', 'zorderz' ),
			__( 'Where do most of our leads come from?', 'zorderz' ),
			__( 'What do we offer?', 'zorderz' ),
			__( 'How do we do things here? Give me the basics.', 'zorderz' ),
		);
	}

	/** The list the page draws three from: the business's own, else Core's; filter `zana_shared_device_starters`. */
	public static function starters(): array {
		$raw  = (string) get_option( self::STARTERS_OPT, '' );
		$list = '' !== trim( $raw ) ? ZANA_Starters::lines( $raw ) : self::default_starters();
		$f    = apply_filters( 'zana_shared_device_starters', $list );
		$list = array_map( static function ( $s ) { return is_string( $s ) ? mb_substr( trim( $s ), 0, 200 ) : ''; }, is_array( $f ) ? $f : $list );
		return array_slice( array_values( array_unique( array_filter( $list, 'strlen' ) ) ), 0, ZANA_Starters::MAX );
	}

	/* ─────────────────────────── an answer ─────────────────────────── */

	/**
	 * One answer for the shared device, from the four sources of the head of this file.
	 *
	 * @param array $history the earlier turns of this chat: { role, content }
	 * @return array{ok:bool,answer:string,error:string,route:string,verdict:string,tier:string,instant:bool,cost:array}
	 */
	public static function answer( int $uid, string $message, array $history ): array {
		$out = array( 'ok' => true, 'answer' => '', 'error' => '', 'route' => 'model', 'verdict' => 'ok', 'tier' => 'unknown', 'instant' => false, 'cost' => array() );
		if ( ! self::serves( $uid ) ) {
			return array( 'ok' => false, 'error' => self::closed(), 'verdict' => 'refuse' ) + $out;
		}
		$by_rule = static function ( ?string $a, string $route, bool $instant ) use ( $out ): ?array {
			return null === $a ? null : array( 'answer' => (string) ZANA_Sealed::cut( $a ), 'route' => $route, 'tier' => 'confirmed', 'instant' => $instant ) + $out;
		};
		$price = ZANA_Price_Route::for_shared_chat( $message, $history );
		$r     = $by_rule( $price, 'price', null !== $price && ZANA_Price_Route::is_answer( $price ) )
			?? $by_rule( ZANA_Page_Nav::route( $message ), 'page', false )
			?? $by_rule( ZANA_Shop_Counts::route( $message ), 'shop_count', true );
		if ( null !== $r ) {
			return $r;
		}

		$counts = ZANA_Shop_Counts::block( $message, $history );
		$docs   = self::documents( $message, $uid );
		$facts  = ZANA_Company_Facts::block( 'viewer', self::FACTS );
		ZANA_Answer_Check::begin( $message, $history, array( 'uid' => $uid ) );
		ZANA_Answer_Check::read( $counts );
		ZANA_Answer_Check::read( $docs . "\n" . $facts, false );
		$messages = array( array( 'role' => 'system', 'content' => self::rules() . ( '' !== $facts ? "\n\n" . trim( $facts ) : '' ) ), array( 'role' => 'system', 'content' => ZANA_Markers::fence( trim( $counts . "\n\n" . $docs ) ) ) );
		foreach ( $history as $h ) {
			$messages[] = array( 'role' => 'assistant' === ( $h['role'] ?? '' ) ? 'assistant' : 'user', 'content' => (string) ( $h['content'] ?? '' ) );
		}
		$messages[] = array( 'role' => 'user', 'content' => $message );
		$typed      = $message . "\n" . implode( "\n", array_map( static function ( $h ) { return 'user' === ( $h['role'] ?? '' ) ? (string) $h['content'] : ''; }, $history ) );
		$client     = ( new ZANA_LLM_Client( $uid ) )->bounded( $typed . "\n" . self::own_contact() );
		$r          = $client->chat( $messages, array( 'budget_s' => self::BUDGET_S, 'max_tokens' => 3000 ) );
		$out['cost'] = array( 'usd' => (float) ( $client->last_numbers['usd'] ?? 0 ), 'model' => (string) ( $client->last_numbers['model'] ?? '' ) );
		if ( empty( $r['ok'] ) ) {
			return array( 'ok' => false, 'error' => (string) ( $r['error'] ?? '' ), 'verdict' => 'refuse' ) + $out;
		}
		$text = self::shown( ZANA_Plain_Math::apply( (string) $r['text'] ) );
		if ( class_exists( 'ZDZ_Answer_Authority' ) ) {
			$g              = ZDZ_Answer_Authority::gate( array( 'channel' => 'chat', 'text' => $text, 'context' => ZANA_Answer_Check::context( $text ) ) );
			$text           = (string) $g['text'];
			$out['verdict'] = (string) $g['verdict'];
		}
		return array( 'answer' => '' !== trim( $text ) ? $text : self::nothing() ) + $out;
	}

	/** What Knowledge's documents for all employees say of a question, without their addresses: a link would open the file. */
	private static function documents( string $question, int $uid ): string {
		try {
			if ( is_callable( self::$knowledge ) ) {
				$t = (string) call_user_func( self::$knowledge, $question, $uid );
			} else {
				$t = class_exists( 'ZKV_ZANA_Bridge' ) && method_exists( 'ZKV_ZANA_Bridge', 'get_context' ) ? (string) ZKV_ZANA_Bridge::get_inventory( $uid ) . "\n" . (string) ZKV_ZANA_Bridge::get_context( $question, self::DOCS, $uid ) : '';
			}
		} catch ( \Throwable $e ) {
			error_log( 'ZANA_Shared_Device: Knowledge could not be read (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the failure's class only.
			return '';
		}
		return trim( self::without_links( $t ) );
	}

	/** Text without a line or token that leads to a document or any other address. */
	private static function without_links( string $t ): string {
		$t = (string) preg_replace( array( '/^\s*Link:.*$/mu', '/^\(Use vault content naturally.*$/mu', '/^Use this content naturally.*$/mu', '/\s*\(vault #\d+\)/u' ), '', $t );
		$t = (string) preg_replace( '/!?\[([^\]\n]{0,300})\]\([^)\n]*\)/u', '$1', $t );
		return (string) preg_replace( array( '/\s*\(?(?:or write )?\[VAULT-[^\]\n]*\]\)?/iu', '#\b(?:https?://|www\.)\S+#iu', '#\S*/vault/\S*#iu' ), '', $t );
	}

	/** The business's own phone and address: the one contact it may say. */
	private static function own_contact(): string {
		if ( ! class_exists( 'ZDZ_Business_Profile' ) ) {
			return '';
		}
		$a = (array) ZDZ_Business_Profile::get( 'contact.address', array() );
		return implode( "\n", array_filter( array( (string) ZDZ_Business_Profile::get( 'contact.phone', '' ), (string) ZDZ_Business_Profile::get( 'contact.phone_alt', '' ), (string) ( $a['street'] ?? '' ), (string) ZDZ_Business_Profile::address_line() ), 'strlen' ) );
	}

	/** What the model wrote, as the device may show it: no card, draft, button, or link, and no amount of money. */
	public static function shown( string $text ): string {
		$text = (string) preg_replace( '/\[([A-Z][A-Z0-9]*_[A-Z0-9_]+)(?::[^\]\n]*)?\][\s\S]*?\[\/\1\]/', '', $text );
		$text = (string) preg_replace( array( '/\[\/?[A-Z][A-Z0-9]*_[A-Z0-9_]+(?::[^\]\n]*)?\]/', '/<!--[\s\S]*?-->/' ), '', $text );
		$text = self::without_links( ZANA_Markers::strip( wp_strip_all_tags( $text ) ) );
		list( $text, $n ) = ZANA_Customer_View::without_amounts( (string) ZANA_Sealed::cut( $text ), '', array(), true );
		$text = trim( (string) preg_replace( "/\n{3,}/", "\n\n", $text ) );
		return $n ? $text . "\n\n" . __( 'Amounts are left out on the shared device. Ask for the price of one item, and it comes from the price book.', 'zorderz' ) : $text;
	}

	private static function nothing(): string {
		return __( 'I have no answer to that on the shared device. Ask how many jobs we did, what an item costs, or how something is done.', 'zorderz' );
	}

	/** The whole of the instructions for such an answer. */
	public static function rules(): string {
		$name  = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::get( 'identity.trading_name', '' ) ) : '';
		$what  = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::get( 'identity.industry', '' ) ) : '';
		$parts = array(
			'You are ' . ZANA_Prompt_Builder::assistant_name() . ' for ' . ( '' !== $name ? $name : 'this business' ) . ( '' !== $what ? ', ' . $what : '' ) . '.',
			"THE SHARED DEVICE: this screen stands where everybody at work can use it. Nobody is signed in as themselves, and the next person reads what you write.\n"
				. "YOU MAY ANSWER:\n"
				. "- How many: jobs, customers, estimates, and leads of the whole business, and how they divide by month, day of the week, town, postal code, product line, and lead source. Rankings of these (the busiest town, the most common product line) are fine.\n"
				. "- How things are done: the products and services, materials, sizes, terms, and routines, from the business's own facts and documents in the data.\n"
				. "Never guess: answer only from the data and facts you were given here. If the number or the fact is not there, say so plainly (\"I don't have that here\") and name something near it that you do have. Never estimate, work out, or assume a figure. A 0 in the counts is a real zero; a count that is not in the data is not 0.\n"
				. "NOT AVAILABLE HERE:\n"
				. "- Revenue, sales totals, income, costs, margins, commission, pay, or any other amount of money. A price is given by the price book itself when somebody asks for one item (\"what does a <item> cost\"): say so, and never write an amount.\n"
				. "- Percentages and shares of the business's figures.\n"
				. "- Figures, hours, schedules, or details of one person at work.\n"
				. "- Customers: no name, address, phone, or email, no list of them, and nothing about one of them. The same for one job, Project, estimate, or invoice.\n"
				. "- Email, messages, the calendar, files, and links to documents.\n"
				. "- Anything that changes, sends, books, or saves something, and remembering anything for later.\n"
				. "WHEN ASKED FOR ONE OF THOSE: one short, friendly sentence that it isn't available on the shared device, then offer a count or a fact you can give. Never answer another question as if it were the one asked, and never speak of permissions or levels.\n"
				. '- Never name a person, also when a document does.',
			ZANA_Prompt_Builder::voice_block(),
			"FORMATTING: plain words and short lists, read from a few steps away. Lead with the answer. No links.",
			ZANA_Prompt_Builder::catalog_block(),
		);
		return implode( "\n\n", array_filter( array_map( 'trim', $parts ), 'strlen' ) );
	}
}
