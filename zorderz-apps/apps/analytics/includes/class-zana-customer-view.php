<?php
/**
 * ZANA_Customer_View -- the chat while its screen is shown to a customer.
 *
 * Somebody sits with a customer, or shares their screen, and asks the chat about a product. Nothing of the business's
 * inside may come up then: no figure, no record, no other customer, no draft. So a person turns customer view on, with
 * the button of a new chat or a word the business chose (Zorderz → Chat), and off again in the band that stands on top
 * while it is on, or with the word. It is the person's own switch, on every device, and ends by itself after HOURS.
 *
 * WHAT THE SERVER DOES WHILE IT IS ON (the instructions say the same, but nothing rests on them):
 *   - chats from before the switch are not listed, opened, or read by the model: a customer sees and gets only what was
 *     said since;
 *   - no app is asked, no figure, record, or document is read, and no route but the business's own website pages answers:
 *     the model gets the question, the products' names, and the facts everybody may see about the business and its
 *     products (answer());
 *   - no change can be prepared, confirmed, sent, or posted, and no file or mailbox opened: every other door of the chat
 *     is closed (gate_rest(), gate_ajax()), also one that is added later;
 *   - an amount of money in an answer is taken out, unless it was typed in this chat since the switch, or is one of the
 *     customer's own or a list price where the business allows those and the person said who looks on (ZANA_Customer_Own:
 *     read before the switch, never after it);
 *   - Messages and the Schedule hide their own panels (they ask the filter `zdz_customer_facing_active`).
 *
 * A Privacy View account has no such switch: its page talks to the server on a road of its own, and shows codes for names.
 * The rest of the site is as it was: customer view is about the chat.
 *
 * @package Zorderz\Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZANA_Customer_View {

	const META     = 'zana_customer_view';   // user meta { until: unix time, after: the person's newest chat when it was turned on }
	const WORD_OPT = 'zana_customer_word';   // the word that turns it on and off, typed as a message; '' (Core): none
	const HOURS    = 4;
	const WORD_MIN = 3;
	const WORD_MAX = 40;

	/** The chat's doors that stay open, after "/analytics/". */
	const OPEN = '#^(?:chat|chat/enqueue|turn/\d+|turn/\d+/stop|sessions|session/\d+|customer-view)$#';
	/** The same for admin-ajax (Privacy View's road, and the background runner). */
	const OPEN_AJAX = array( 'zana_send_message', 'zana_load_session', 'zana_list_sessions', 'zana_refresh_nonce', 'zana_run_loopback', 'zana_push_subscribe', 'zana_push_unsubscribe' );

	/** @var callable|null tests: the time */
	public static $now = null;

	public static function init(): void {
		add_filter( 'zdz_customer_facing_active', array( __CLASS__, 'active' ), 10, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'gate_rest' ), 0, 3 );
		add_action( 'admin_init', array( __CLASS__, 'gate_ajax' ), 0 );
	}

	private static function now(): int {
		return is_callable( self::$now ) ? (int) call_user_func( self::$now ) : time();
	}

	/* ─────────────────────────── the switch ─────────────────────────── */

	/** @return array{until:int,after:int} */
	private static function state( int $uid ): array {
		$m = $uid > 0 ? get_user_meta( $uid, self::META, true ) : array();
		$m = is_array( $m ) ? $m : array();
		return array( 'until' => (int) ( $m['until'] ?? 0 ), 'after' => (int) ( $m['after'] ?? 0 ) );
	}

	/** Is customer view on for this person (0: whoever is signed in)? */
	public static function on( int $uid = 0 ): bool {
		$uid = $uid > 0 ? $uid : (int) get_current_user_id();
		return self::state( $uid )['until'] > self::now();
	}

	/** When it ends, as a time of day; '' when it is off. */
	public static function until( int $uid ): string {
		$t = self::state( $uid )['until'];
		return $t > self::now() ? (string) wp_date( (string) get_option( 'time_format', 'g:i a' ), $t ) : '';
	}

	/** Turns it on or off. Never for the shared device, which has no chat, and never on for a Privacy View account. */
	public static function set( int $uid, bool $on ): bool {
		if ( $uid <= 0 || ( $on && class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( $uid ) ) || ( class_exists( 'ZANA_LLM_Client' ) && ZANA_LLM_Client::is_shared_device( $uid ) ) ) {
			return false;
		}
		if ( ! $on ) {
			ZANA_Customer_Own::forget( $uid );
			delete_user_meta( $uid, self::META );
			return ! self::on( $uid );
		}
		global $wpdb;
		$after = self::on( $uid ) ? self::state( $uid )['after']
			: (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM ' . ZANA_DB::sessions_table() . ' WHERE user_id = %d', $uid ) );   // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the app's own table; the value is bound
		update_user_meta( $uid, self::META, array( 'until' => self::now() + self::HOURS * 3600, 'after' => $after ) );
		return self::on( $uid );
	}

	/** May this chat be read and gone on with now? While customer view is on: one that was started since. */
	public static function may_open( int $uid, int $session_id ): bool {
		return ! self::on( $uid ) || $session_id > self::state( $uid )['after'];
	}

	/** The part of a WHERE that keeps to those chats ('' when it is off). */
	public static function only_since( int $uid ): string {
		return self::on( $uid ) ? ' AND id > ' . self::state( $uid )['after'] : '';
	}

	/** Filter zdz_customer_facing_active: another app asks before it draws something of its own. */
	public static function active( $on, $uid = 0 ) {
		return $on || self::on( (int) $uid );
	}

	/** The business's word, or ''. */
	public static function word(): string {
		return self::sanitize_word( get_option( self::WORD_OPT, '' ) );
	}

	public static function sanitize_word( $v ): string {
		$w = mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', is_scalar( $v ) ? wp_strip_all_tags( (string) $v ) : '' ) ) );
		return mb_strlen( $w ) >= self::WORD_MIN && mb_strlen( $w ) <= self::WORD_MAX ? $w : '';
	}

	/** Is this whole message the word? */
	public static function is_word( string $message ): bool {
		$w = self::word();
		return '' !== $w && mb_strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $message ), " \t\n.!" ) ) === $w;
	}

	/** What the switch says. */
	public static function said( int $uid ): string {
		$own = ZANA_Customer_Own::kept( $uid );
		if ( $own ) {
			/* translators: 1: a time of day, 2: a customer */
			return sprintf( __( 'Customer view is on until %1$s, for %2$s. Only their own estimates and invoices and the list prices can be asked about.', 'zorderz' ), self::until( $uid ), $own['name'] );
		}
		return self::on( $uid )
			/* translators: %s: a time of day */
			? sprintf( __( 'Customer view is on until %s. Company figures, records, and changes are off.', 'zorderz' ), self::until( $uid ) )
			: __( 'Customer view is off.', 'zorderz' );
	}

	/* ─────────────────────────── the doors ─────────────────────────── */

	public static function routes(): void {
		register_rest_route( ZDZ_REST_NS, '/analytics/customer-view', array(
			'methods'             => 'POST',
			'callback'            => array( __CLASS__, 'rest_set' ),
			'permission_callback' => array( 'ZANA_REST', 'can_access' ),
			'args'                => array( 'on' => array( 'required' => true, 'sanitize_callback' => 'rest_sanitize_boolean' ) ),
		) );
		register_rest_route( ZDZ_REST_NS, '/analytics/customer-view/find', array(
			'methods'             => 'POST',
			'callback'            => array( 'ZANA_Customer_Own', 'rest_find' ),
			'permission_callback' => array( 'ZANA_REST', 'can_access' ),
		) );
	}

	public static function rest_set( WP_REST_Request $request ) {
		$uid = (int) get_current_user_id();
		$who = $request->get_param( 'customer' );   // { id, name }: who looks on. What may be shown of them is read now, before the view is on
		if ( $request->get_param( 'on' ) && is_array( $who ) ) {
			if ( self::on( $uid ) ) {
				return new WP_Error( 'zana_customer_view', self::closed(), array( 'status' => 403 ) );
			}
			if ( ! ZANA_Customer_Own::may( $uid ) || ! ZANA_Customer_Own::take( $uid, absint( $who['id'] ?? 0 ), is_string( $who['name'] ?? null ) ? sanitize_text_field( $who['name'] ) : '' ) ) {
				return new WP_Error( 'zana_customer_own', __( 'No estimate or invoice of this customer could be read. Customer view can go on without amounts.', 'zorderz' ), array( 'status' => 409 ) );
			}
		} elseif ( ! self::on( $uid ) ) {
			ZANA_Customer_Own::forget( $uid );
		}
		if ( ! self::set( $uid, (bool) $request->get_param( 'on' ) ) ) {
			return new WP_Error( 'zana_customer_view', __( 'That did not work. Try again.', 'zorderz' ), array( 'status' => 400 ) );
		}
		return rest_ensure_response( array( 'on' => self::on( $uid ), 'message' => self::said( $uid ) ) );
	}

	/** Every other route of the chat is closed while a customer looks on. */
	public static function gate_rest( $response, $handler, $request ) {
		$route = is_object( $request ) && method_exists( $request, 'get_route' ) ? strtolower( (string) $request->get_route() ) : '';   // WordPress finds a route in any case
		$base  = strtolower( '/' . ZDZ_REST_NS . '/analytics/' );
		if ( is_wp_error( $response ) || 0 !== strpos( $route, $base ) || ! self::on() || preg_match( self::OPEN, substr( $route, strlen( $base ) ) ) ) {
			return $response;
		}
		return new WP_Error( 'zana_customer_view', self::closed(), array( 'status' => 403 ) );
	}

	public static function gate_ajax(): void {
		$a = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';   // phpcs:ignore WordPress.Security.NonceVerification -- only refuses; the action checks its own nonce
		if ( wp_doing_ajax() && self::closes_ajax( $a ) ) {
			wp_send_json_error( array( 'message' => self::closed() ), 403 );
		}
	}

	/** Is this admin-ajax action one of the chat's that is closed now? */
	public static function closes_ajax( string $action ): bool {
		return 0 === strpos( $action, 'zana_' ) && ! in_array( $action, self::OPEN_AJAX, true ) && self::on();
	}

	private static function closed(): string {
		return __( 'Customer view is on. Turn it off first.', 'zorderz' );
	}

	/* ─────────────────────────── an answer ─────────────────────────── */

	/**
	 * One answer for the screen a customer sees.
	 *
	 * @param array $history the earlier turns of this chat, all since the switch: { role, content }
	 * @param array $ctx     { budget_s, web: bool }
	 * @return array{ok:bool,answer:string,error:string,route:string,verdict:string,cost:array}
	 */
	public static function answer( int $uid, string $message, array $history, array $ctx = array() ): array {
		$out = array( 'ok' => true, 'answer' => '', 'error' => '', 'route' => 'model', 'verdict' => 'ok', 'cost' => array() );
		$a   = class_exists( 'ZANA_Page_Nav' ) ? ZANA_Page_Nav::route( $message ) : null;
		if ( null !== $a ) {
			return array( 'answer' => (string) $a, 'route' => 'page' ) + $out;   // a page of the business's own website
		}
		$kept     = ZANA_Customer_Own::kept( $uid );   // what was read of the customer who looks on, before the view began
		$messages = array( array( 'role' => 'system', 'content' => self::rules( $kept ? ZANA_Customer_Own::rules( $uid, $kept ) : '' ) ) );
		foreach ( $history as $h ) {
			$messages[] = array( 'role' => 'assistant' === ( $h['role'] ?? '' ) ? 'assistant' : 'user', 'content' => (string) ( $h['content'] ?? '' ) );
		}
		$messages[] = array( 'role' => 'user', 'content' => $message );
		$client     = new ZANA_LLM_Client( $uid );
		$r          = $client->chat( $messages, array( 'budget_s' => (int) ( $ctx['budget_s'] ?? 90 ), 'web' => ! empty( $ctx['web'] ) ) );
		$out['cost'] = array( 'usd' => (float) ( $client->last_numbers['usd'] ?? 0 ), 'model' => (string) ( $client->last_numbers['model'] ?? '' ) );
		if ( empty( $r['ok'] ) ) {
			return array( 'ok' => false, 'error' => (string) ( $r['error'] ?? '' ) ) + $out;
		}
		$own  = $message . "\n" . implode( "\n", array_map( static function ( $h ) { return 'user' === ( $h['role'] ?? '' ) ? (string) $h['content'] : ''; }, $history ) );
		$text = self::shown( ZANA_Plain_Math::apply( (string) $r['text'] ), $own, $kept ? ZANA_Customer_Own::allowed( $uid, $kept ) : array() );
		if ( class_exists( 'ZDZ_Answer_Authority' ) ) {
			$g              = ZDZ_Answer_Authority::gate( array( 'channel' => 'chat', 'text' => $text, 'context' => array( 'evidence' => array(), 'records' => false, 'figures' => 'skip', 'claims' => 'own' ) ) );
			$text           = (string) $g['text'];
			$out['verdict'] = (string) $g['verdict'];
		}
		if ( class_exists( 'ZANA_Web_Note' ) ) {
			$text = rtrim( $text ) . ZANA_Web_Note::disclosure( ! empty( $ctx['web'] ) );
		}
		return array( 'answer' => $text ) + $out;
	}

	/** An answer's words as a customer may see them: no card, no draft, no button, no amount of money that was not typed here or is not in $cents. */
	public static function shown( string $text, string $typed = '', array $cents = array() ): string {
		$text = (string) preg_replace( '/\[([A-Z][A-Z0-9]*_[A-Z0-9_]+)(?::[^\]\n]*)?\][\s\S]*?\[\/\1\]/', '', $text );
		$text = (string) preg_replace( array( '/\[\/?[A-Z][A-Z0-9]*_[A-Z0-9_]+(?::[^\]\n]*)?\]/', '/<!--[\s\S]*?-->/' ), '', $text );
		$text = class_exists( 'ZANA_Sealed' ) ? (string) ZANA_Sealed::cut( ZANA_Markers::strip( wp_strip_all_tags( $text ) ) ) : ZANA_Markers::strip( wp_strip_all_tags( $text ) );
		list( $text, $n ) = self::without_amounts( $text, $typed, $cents );
		return $n ? rtrim( $text ) . "\n\n" . ( $cents ? __( 'Customer view is on, so other amounts are left out.', 'zorderz' ) : __( 'Customer view is on, so amounts are left out.', 'zorderz' ) ) : $text;
	}

	/** Words that make the figure beside them money. "Pounds" are one only where money is counted in them: a shelf holds 50 pounds. */
	const MONEY   = 'dollars?|bucks?|cents?|pence|euros?|francs?|franken|rappen|yen|yuan|rupees?|rupiah|pesos?|reais|rands?|kron(?:a|or|er|en)|zlot(?:y|ych|ys)|lakhs?|crores?';
	const POUNDS  = array( 'GBP', 'EGP', 'LBP', 'SDG', 'SYP', 'FKP', 'GIP', 'SHP' );
	const CODES   = 'USD|EUR|GBP|CHF|CAD|AUD|NZD|SEK|NOK|DKK|PLN|CZK|HUF|JPY|CNY|INR|MXN|BRL|ZAR|SGD|HKD|KRW|TRY|ILS|AED|SAR';
	/** Words of a price: a bare figure after one of them, in the same sentence, is what something costs. */
	const PRICED  = 'pric(?:e|es|ed|ing)|costs?|costing|charg(?:e|es|ed|ing)|fees?|rates?|quot(?:e|es|ed)|budgets?|pay|paid|spend|worth|start(?:s|ing)? (?:at|from)|go(?:es)? for|runs?(?: you)?(?: about| around)?(?= \d)|kost(?:et|en)|precios?|cuestan?|prix|co[uû]te(?:nt)?|prezz[oi]|prijs|pris(?:et)?|cena';
	/** The same where no counts are spoken of: "Total: 62" on the shared device is how many jobs. */
	const PRICED_TOO = 'totals?|balance|ow(?:e|es|ed|ing)|deposits?|msrp|bill(?:s|ed)?|invoiced|revenue|sales of|sold (?:for|at)';
	/** What may follow such a figure. Anything else says what it counts: "10 years", "24 inches", "3 coats". */
	const AFTER   = '\z|\n|[.,;:!?)\]*_\/\x{2013}\x{2014}-](?!\d)|(?:per|each|an?|apiece|plus|and|or|installed|delivered|total|in total|upwards?|depending|if|with|before|after|including|at|for (?:the|an?|each|one|two|both|all|it|your|this|that))(?!\p{L})';
	/** Before a figure: it is a telephone number, a day, or the name of something, whatever stands before that. */
	const NO_SUM  = 'call|phone|telephone|text|dial|ring|tel|fax|sms|whatsapp|number|no|nr|model|series|type|size|order|item|page|step|jan\w*|feb\w*|mar(?:ch)?|apr\w*|may|june?|july?|aug\w*|sep\w*|oct\w*|nov\w*|dec\w*|until|by';
	const SPELLED = 'one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|(?:thir|four|fif|six|seven|eigh|nine)teen|twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety|hundreds?|thousands?|millions?|few|couple|half';

	/**
	 * The text with each amount as "$…" (the business's own sign), and how many there were: with a sign or a currency before
	 * or after it, whatever the currency; both ends of a range ("$300 to 500"); in words ("four hundred dollars"); and a bare
	 * figure after a word of a price ("it costs around 1,200"). One that was typed stays. A customer may read "…" once too
	 * often, never a price.
	 *
	 * @param int[] $cents  amounts that may stay, in hundredths: the one customer's own and the list prices (ZANA_Customer_Own)
	 * @param bool  $counts the text tells how many (the shared device): "Total: 62" and "120 each" are no money then
	 * @return array{0:string,1:int}
	 */
	public static function without_amounts( string $text, string $typed = '', array $cents = array(), bool $counts = false ): array {
		$text  = (string) preg_replace( '/[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{E100}-\x{F8FF}]/u', '', $text );   // what is not seen parts no sign from its figure; the last are our own marks, below
		$own   = trim( (string) ( ZDZ_Answer_Authority::currency()['sigil'] ?? '$' ) );
		$gone  = ( '' !== $own ? $own : '$' ) . "\u{2026}";
		$code  = class_exists( 'ZDZ_Business_Profile' ) ? strtoupper( trim( (string) ZDZ_Business_Profile::get( 'locale.currency', 'USD' ) ) ) : 'USD';
		$plain = static function ( string $figure ): string { return (string) preg_replace( '/\D+/', '', $figure ); };
		$num   = '(?:\d{1,3}(?: \d{3})+(?!\d)(?:[.,]\d{1,2})?|\d(?:[\d.,\'\x{2019}\x{00A0}\x{202F}\x{2009}]*\d)?)';
		$fig   = $num . '(?:[.,:][-\x{2013}](?!\d))?(?:\s?(?:k|m|hundred|thousand|million|lakhs?|crores?)(?!\p{L}))?';
		$gap   = '[\s*_`~]{0,4}';
		$to    = '\s?(?:[-\x{2013}\x{2014}\/+]|(?<!\p{L})(?:to|and|or|plus|bis|und|et|y|a|\x{00E0})(?!\p{L}))\s?';
		$sign  = '(?:(?<!\p{L})(?:\p{Lu}{1,2}|U\.S\.)?\p{Sc}|(?<!\p{L})(?-i:' . self::CODES . ( preg_match( '/^[A-Z]{3}$/', $code ) ? '|' . $code : '' ) . ')(?!\p{L})|(?<!\p{L})(?-i:' . ( 'CHF' === $code ? 'Fr\.|' : '' ) . 'Rs\.?|kr\.?|z\x{0142}|K\x{010D}' . ( preg_match( '/\p{L}/u', $own ) ? '|' . preg_quote( $own, '/' ) : '' ) . ')(?!\p{L})|[\x{5186}\x{5143}\x{C6D0}])';
		$word  = '(?:U\.?S\.?\s)?(?:' . self::MONEY . ( in_array( $code, self::POUNDS, true ) ? '|pounds?|quid' : '' ) . ')(?!\p{L})';
		$mine  = array();
		if ( preg_match_all( '/' . $num . '/u', $typed, $m ) ) {
			$mine = array_fill_keys( array_map( $plain, $m[0] ), true );
		}
		// May every figure of this amount be said? Each has to be one of $cents by itself: "1.2k" is not 1.20.
		$known = static function ( string $amount, array $figures ) use ( $cents, $own ): bool {
			if ( ! $cents || ! $figures || preg_match( '/\d\s?(?:k|m|hundred|thousand|million|lakhs?|crores?)(?!\p{L})/iu', $amount ) ) {
				return false;
			}
			foreach ( $figures as $f ) {
				$v = ZDZ_Figure_Check::money_in( ( '' !== $own ? $own : '$' ) . rtrim( $f, "., '" ) );
				if ( 1 !== count( $v ) || ! in_array( (int) round( $v[0]['value'] * 100 ), $cents, true ) ) {
					return false;
				}
			}
			return true;
		};
		// An amount that stays is a mark until the end, so that the next one of its sentence is looked at too.
		$kept = array();
		$n    = 0;
		$cut  = static function ( string $amount ) use ( $mine, $num, $plain, $typed, $gone, $known, &$kept, &$n ): string {
			$raw = preg_match_all( '/' . $num . '/u', $amount, $m ) ? $m[0] : array();
			$all = array_map( $plain, $raw );
			if ( ( $all ? ! array_diff( $all, array_map( 'strval', array_keys( $mine ) ) ) : false !== mb_stripos( $typed, trim( $amount ) ) ) || $known( $amount, $raw ) ) {
				if ( count( $kept ) < 6000 ) {
					$mark          = mb_chr( 0xE100 + count( $kept ), 'UTF-8' );
					$kept[ $mark ] = $amount;
					return $mark;
				}
			}
			$n++;
			return $gone;
		};
		$each = $counts ? array() : array(
			'/(?<![\p{L}\d.,#])(?:\d{1,3}(?:[.,]\d{3})+|\d{3,})(?:[.,]\d{2})?(?=\s?(?:(?:each|apiece|ea)(?!\p{L})|(?:per |\/ ?)(?!(?:cent|percent|minute|min|second|sec|inch|in|foot|ft|yard|cm|mm|m|kg|lb|sq|square|day|month|year)(?!\p{L}))\p{L}))/iu' => static function ( $m ) use ( $cut ) { return $cut( $m[0] ); },   // "4,300 each", "4300 per lamp"
		);
		$text = (string) preg_replace_callback_array( array(
			'/' . $sign . $gap . $fig . '(?:' . $to . '(?:' . $sign . ')?' . $gap . $fig . ')?(?:\s?' . $word . ')?/iu' => static function ( $m ) use ( $cut ) { return $cut( $m[0] ); },
			'/(?<![\p{L}\d.,])(?:' . $fig . $to . ')?' . $fig . $gap . '(?:' . $word . '|' . $sign . '(?![\s*_]*[\d\x{2026}]))/iu' => static function ( $m ) use ( $cut ) { return $cut( $m[0] ); },
			'/(?<![\p{L}\d.,])' . $num . '[.,:][-\x{2013}](?![\d\p{L}])/u' => static function ( $m ) use ( $cut ) { return $cut( $m[0] ); },   // "1200,-" and "1200:-" are money by themselves
			'/(?<!\p{L})(?:an?[\s-]+)?(?:(?:' . self::SPELLED . ')[\s-]+(?:(?:and|of|an?)\s+)?){1,8}' . $word . '/iu' => static function ( $m ) use ( $cut ) { return $cut( $m[0] ); },
		) + $each, $text );
		for ( $again = true, $i = 0; $again && $i < 20; $i++ ) {   // one sentence can name several
			$was  = $n + count( $kept );
			$text = (string) preg_replace_callback( '/(?<!\p{L})((?:' . self::PRICED . ( $counts ? '' : '|' . self::PRICED_TOO ) . ')(?!\p{L})[^.!?\n]{0,60}?)(?<![\p{L}\d.,#+\x{00D7}-])(?<![x\x{00D7}\d]\s)(?<!\d:)(?!\d{3}[-.\s]\d{3,4}(?:[-.\s]\d{2,4})?(?!\d))((?=\d[\d.,\'\x{2019}\x{00A0} ]*\d)' . $fig . '(?:' . $to . $fig . ')?)(?=\s*(?:' . self::AFTER . '))/iu', static function ( $m ) use ( $cut ) {
				return $m[1] . ( preg_match( '/(?<!\p{L})(?:' . self::NO_SUM . ')(?!\p{L})(?:[\s.:#(+]|us|me|the)*\z/iu', $m[1] ) ? $m[2] : $cut( $m[2] ) );
			}, $text );
			$again = $n + count( $kept ) > $was;
		}
		$text = strtr( $text, $kept );
		return array( $text, $n );
	}

	/** The whole of the instructions for such an answer. $own: ZANA_Customer_Own::rules(), when a customer was named. */
	public static function rules( string $own = '' ): string {
		$name  = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::get( 'identity.trading_name', '' ) ) : '';
		$what  = class_exists( 'ZDZ_Business_Profile' ) ? trim( (string) ZDZ_Business_Profile::get( 'identity.industry', '' ) ) : '';
		$parts = array(
			'You are ' . ( class_exists( 'ZANA_Prompt_Builder' ) ? ZANA_Prompt_Builder::assistant_name() : 'the assistant' ) . ' for ' . ( '' !== $name ? $name : 'this business' ) . ( '' !== $what ? ', ' . $what : '' ) . '.',
			"CUSTOMER VIEW IS ON: a customer reads this screen while you answer.\n"
				. ( '' !== $own ? '' : "- Never state an amount of money: no price, cost, total, or budget. Asked for a price, say that they will get a quote for exactly what they need.\n" )
				. "- Never speak of the inside of the business: no names or short codes of the people who work here, no plans, no figures, no problems.\n"
				. "- Never name or describe another customer.\n"
				. ( '' !== $own ? '' : "- No record of the business was read for this answer: no customer, estimate, invoice, or job. Asked for one, say that customer view is on and that it can be looked up afterwards. Never say that it does not exist or that nothing was found.\n" )
				. "- Nothing can be changed, sent, or booked from here, and you write no email and no message.\n"
				. "- Do explain the products and services: what they are, what they are good for, how to choose, and how to care for them. Do not promise what the facts below do not say.\n"
				. '- Write to the customer: plain, friendly, and short.',
			class_exists( 'ZANA_Prompt_Builder' ) ? ZANA_Prompt_Builder::voice_block() : '',
			"FORMATTING: plain words and short lists. Lead with the answer.",
			class_exists( 'ZANA_Prompt_Builder' ) ? ZANA_Prompt_Builder::catalog_block() : '',
			class_exists( 'ZANA_Company_Facts' ) ? ZANA_Company_Facts::block( 'viewer', array( 'business', 'products', 'do_not' ) ) : '',
			$own,
		);
		return implode( "\n\n", array_filter( array_map( 'trim', $parts ), 'strlen' ) );
	}
}
