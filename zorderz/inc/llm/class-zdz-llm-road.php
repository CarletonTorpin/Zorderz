<?php
/**
 * ZDZ_LLM_Road -- one question from an app to whatever Ai the site has, with customer details coded on every road.
 *
 *   ZDZ_LLM_Road::ask( $role, $request, $ctx ) -> array|WP_Error
 *     $role     a kind of call of the router's table (classify, extract, read_document, write ...)
 *     $request  system (string: the app's own instructions), content (string, or parts as the router takes them:
 *               text with `company`, image, pdf) or messages (a list of role + content), max_output (int), json (bool:
 *               the answer is JSON, so a detail is put back as it is written inside a JSON string; 'auto': when it reads
 *               like JSON), cover (a
 *               ZDZ_LLM_Cover whose covers stand in the words), drop (bool: the covers and codes are taken out of the
 *               answer instead of put back), plain (string[]: product words that are never a name on their own in this
 *               question), sums (bool: an outside service is not told sums of money and long numbers either), checked (bool: the
 *               app took everybody out of these words itself, ZDZ_Plain_Words::clean(): only the last look is left), and for the
 *               gateway: temperature, knobs (how hard to think, in any family's words)
 *     $ctx      caller (an app id from the router's table), user_id, seconds (the most this may take; null: no limit of
 *               the caller's own), model and key (the gateway's; '' = the platform's), client (a gateway client the
 *               caller holds already), one_try (bool: no fallback model at the gateway), show (bool, default true: the details are put back as words; false: "a customer")
 *     returns   text (the details put back), via (router | gateway), model, usd, cut (the answer stopped at the output
 *               limit), coded (how many details went as codes)
 *     fails     WP_Error 'zdz_road_<kind>' with a sentence a person can act on, and data { kind, via, status }
 *
 * WHICH ROAD
 *   router    ZDZ_Core_LLM: the business's own models, prices and budget. Taken as soon as it is set up.
 *   gateway   the site's model gateway (ZDZ_Core_Poe), where that is all a site has. Its calls are counted in the same
 *             ledger and against the same budget, when one is set.
 *   A failure on a road is said as one: a question is never asked again on the other road, so a used-up budget or a
 *   refused key cannot be walked around. `road` in $ctx ('gateway': an app's administrator named a model of the gateway
 *   for this question) and the filter zdz_ai_road ( road, caller, role ) say which one goes first.
 *
 * WHAT LEAVES THE SITE is the same on both: the instructions as business text, everything else through ZDZ_Private's
 * coder (customers on the books, streets, phones, e-mails; gate codes are cut), codes as the router's short handles. The
 * details an app holds in its own columns it covers itself, with ZDZ_LLM_Cover. No coder: nothing is sent. Only codes
 * that were sent are read back.
 *
 * AN OUTSIDE SERVICE IS TOLD LESS. The gateway passes a question on to whoever runs its models, and a provider the router was
 * pointed at may keep it (outside()). There every word that is not known to be harmless is held here too, as a stand-in that
 * comes back in the answer (ZDZ_LLM_Stand_Ins): a tenant, a neighbor, a name with a slip in it, and a product no list knows.
 * An app whose question needs no name at all takes them out itself first (ZDZ_Plain_Words::clean()).
 *
 * Nothing here logs or keeps a word of a question or an answer.
 *
 * @package Zorderz
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-zdz-llm-stand-ins.php';

class ZDZ_LLM_Road {

	/** The most a question may take when its caller sets no limit (seconds). */
	const WAIT_S = 120;

	/** What a model is told about codes, after the app's own instructions. */
	const NOTE = "\n\nPrivate details in this text are replaced by codes: a short code that starts with c: or e: and stands between "
		. 'two special characters, Unicode U+27E6 before it and U+27E7 after it, or a mark like [private 1]. Each stands for a '
		. "customer's name, phone number, e-mail or street; the same code is always the same detail. Read a code as the detail it "
		. 'stands for. Wherever you would write that detail, write its code exactly as it is given, both special characters '
		. 'included: never write those two as ordinary square brackets, never leave them out, and never translate a code, split it, '
		. 'change it, guess what it stands for, or write one you were not given. A mark in square brackets that says a code is '
		. 'sealed is a number that was taken out.';

	/** @var callable|null fn( role, request, ctx ) in place of ZDZ_Core_LLM::ask() (the suites) */
	public static $router = null;
	/** @var callable|null fn( key, model ) returns a gateway client in place of a new ZDZ_Core_Poe (the suites) */
	public static $gateway = null;
	/** @var object|null the coder in place of the site's (the suites) */
	public static $coder = null;

	/* ================================================================== which road */

	/** The coder every question goes through, or null: then nothing is sent. */
	private static function coder() {
		try {
			$c = null !== self::$coder ? self::$coder : ( class_exists( 'ZDZ_Private' ) ? ZDZ_Private::for( ZDZ_Core_LLM::CODER ) : null );
			return ZDZ_Core_LLM::coder_ok( $c ) ? $c : null;
		} catch ( Throwable $e ) {
			return null;
		}
	}

	/**
	 * What the router still needs before it can answer this kind of call: '' (nothing), 'model', 'key', 'workspace',
	 * 'prices' or 'budget'.
	 */
	public static function router_lacks( string $role ): string {
		$r = ZDZ_Core_LLM::role( $role );
		if ( ! $r || '' === (string) $r['model'] ) {
			return 'model';
		}
		if ( 'anthropic' === $r['provider'] ) {
			if ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_credential' ) && '' === trim( (string) ZDZ_Core_Settings::get_credential( 'anthropic_api_key' ) ) ) {
				return 'key';
			}
			if ( '' === ZDZ_LLM_Anthropic::workspace() ) {
				return 'workspace';
			}
			if ( null === ZDZ_Core_LLM::prices_for( $r['model'] ) ) {
				return 'prices';
			}
		}
		return ZDZ_Core_LLM::budgets()['set'] ? '' : 'budget';
	}

	/** The gateway's model for a question: the caller's, else the platform's. */
	private static function gateway_model( array $ctx ): string {
		$m = trim( (string) ( $ctx['model'] ?? '' ) );
		return '' !== $m ? $m : ( class_exists( 'ZDZ_Model_Registry' ) ? ZDZ_Model_Registry::base_model() : '' );
	}

	private static function gateway_key( array $ctx ): string {
		$k = trim( (string) ( $ctx['key'] ?? '' ) );
		return '' !== $k ? $k : ( class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_poe_api_key' ) ? trim( (string) ZDZ_Core_Settings::get_poe_api_key() ) : '' );
	}

	/** Can the gateway be asked: is its client there, with a key and a model? */
	public static function gateway_ready( array $ctx = array() ): bool {
		return '' !== self::gateway_model( $ctx ) && ( null !== self::$gateway || is_object( $ctx['client'] ?? null ) || ( class_exists( 'ZDZ_Core_Poe' ) && '' !== self::gateway_key( $ctx ) ) );
	}

	/** The road a question of this kind takes now: 'router', 'gateway', or '' (nothing is set up). */
	public static function road( string $role, array $ctx = array() ): string {
		$first = 'gateway' === ( $ctx['road'] ?? '' ) ? 'gateway' : 'router';
		/** Which road goes first for an app's questions of a kind: 'router' or 'gateway'. The other is taken when that one is not set up. */
		$first  = function_exists( 'apply_filters' ) ? apply_filters( 'zdz_ai_road', $first, (string) ( $ctx['caller'] ?? '' ), $role ) : $first;
		$router = '' === self::router_lacks( $role );
		$gate   = self::gateway_ready( $ctx );
		if ( 'gateway' === $first && $gate ) {
			return 'gateway';
		}
		return $router ? 'router' : ( $gate ? 'gateway' : '' );
	}

	public static function ready( string $role, array $ctx = array() ): bool {
		return '' !== self::road( $role, $ctx );
	}

	/** Would a question of this kind go to a service that keeps what it is asked, or passes it on? False where nothing answers. */
	public static function outside( string $role, array $ctx = array() ): bool {
		$road = self::road( $role, $ctx );
		return 'gateway' === $road || ( 'router' === $road && ZDZ_Core_LLM::passes_on( $role ) );
	}

	/** Who answers, or what is missing, in words for a settings page. */
	public static function road_words( string $role, array $ctx = array() ): string {
		$road = self::road( $role, $ctx );
		if ( 'router' === $road ) {
			return __( 'The site’s Ai answers, with customer details coded, inside its monthly budget.', 'zorderz' );
		}
		$lacks = array(
			'model'     => __( 'it has no model yet (Zorderz → Ai usage)', 'zorderz' ),
			'key'       => __( 'its key is not set (Zorderz → Credentials)', 'zorderz' ),
			'workspace' => __( 'the workspace its key belongs to is not set (Zorderz → Credentials)', 'zorderz' ),
			'prices'    => __( 'its model has no prices yet (Zorderz → Ai usage)', 'zorderz' ),
			'budget'    => __( 'it has no monthly budget yet (Zorderz → Ai usage)', 'zorderz' ),
		);
		$why   = $lacks[ self::router_lacks( $role ) ] ?? '';
		/* translators: %s: what is missing ("it has no monthly budget yet (Zorderz → Ai usage)") */
		$why   = '' !== $why ? ' ' . sprintf( __( 'The site’s Ai is not used: %s.', 'zorderz' ), $why ) : '';
		return ( 'gateway' === $road
			? __( 'The model gateway answers. It is told only words that are known to be harmless.', 'zorderz' )
			: __( 'Nothing answers yet: set up the site’s Ai, or the model gateway’s key and model.', 'zorderz' ) ) . $why;
	}

	/* ================================================================== the question */

	public static function ask( string $role, array $request, array $ctx = array() ) {
		$ctx  += array( 'caller' => '', 'user_id' => 0, 'seconds' => null, 'show' => true );
		$coder = self::coder();
		if ( ! $coder ) {
			return self::failed( 'coder' );
		}
		$road = self::road( $role, $ctx );
		if ( '' === $road ) {
			return self::failed( 'none' );
		}
		$msgs = self::messages( $request );
		if ( ! $msgs ) {
			return self::failed( 'bad', $road );
		}
		$undo = self::with_plain_words( $coder, (array) ( $request['plain'] ?? array() ) );
		try {
			$r = 'router' === $road ? self::by_router( $role, $msgs, $request, $ctx ) : self::by_gateway( $role, $msgs, $request, $ctx, $coder );
		} catch ( Throwable $e ) {
			if ( function_exists( 'error_log' ) ) {
				error_log( 'ZDZ_LLM_Road: a question stopped (' . get_class( $e ) . ').' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a class name only
			}
			$r = self::failed( 'other', $road );
		} finally {
			$undo();
		}
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$r['text']   = self::words( (string) $r['text'], $request, $ctx, $coder );
		$r['via']    = $road;
		$r['coded'] += ( $request['cover'] ?? null ) instanceof ZDZ_LLM_Cover ? $request['cover']->count() : 0;
		return $r;
	}

	/** The request's messages, each a role and a list of parts; [] when there is nothing to ask. */
	private static function messages( array $request ): array {
		$in  = is_array( $request['messages'] ?? null ) ? $request['messages'] : array( array( 'role' => 'user', 'content' => $request['content'] ?? '' ) );
		$out = array();
		foreach ( $in as $m ) {
			$c     = is_array( $m ) ? ( $m['content'] ?? '' ) : '';
			$parts = array();
			foreach ( is_array( $c ) ? $c : array( array( 'type' => 'text', 'text' => (string) $c ) ) as $p ) {
				if ( is_array( $p ) && ( 'text' !== ( $p['type'] ?? '' ) || '' !== trim( (string) ( $p['text'] ?? '' ) ) ) ) {
					$parts[] = $p;
				}
			}
			if ( $parts ) {
				$out[] = array( 'role' => 'assistant' === ( $m['role'] ?? '' ) ? 'assistant' : 'user', 'content' => $parts );
			}
		}
		return $out && 'user' === end( $out )['role'] ? $out : array();
	}

	/**
	 * For the length of one question the app's product words are plain words to the coder: a surname that is also one of
	 * them is not coded in a product's name. The names' own lists are read first, so what is kept of them is the site's.
	 * Returns the way back.
	 */
	private static function with_plain_words( $coder, array $words ): callable {
		$words = array_values( array_filter( $words, static function ( $w ) { return is_string( $w ) && '' !== trim( $w ); } ) );
		if ( ! $words || ! function_exists( 'add_filter' ) || ! function_exists( 'remove_filter' ) || ! method_exists( $coder, 'index' ) ) {
			return static function () {};
		}
		$coder->index();
		$add  = static function ( $list ) use ( $words ) {
			$out = is_array( $list ) ? $list : array();
			foreach ( $words as $w ) {
				foreach ( (array) preg_split( '/[^\p{L}\p{N}]+/u', mb_strtolower( $w, 'UTF-8' ), -1, PREG_SPLIT_NO_EMPTY ) as $one ) {
					array_push( $out, $one, (string) preg_replace( '/s$/u', '', $one ), $one . 's' );
				}
			}
			return $out;
		};
		$again = static function () use ( $coder ) {
			ZDZ_Private::flush_lists();
			$coder->new_request();
		};
		add_filter( 'zdz_private_plain_words', $add );
		add_filter( 'zdz_private_not_first_names', $add );
		$again();
		return static function () use ( $add, $again ) {
			remove_filter( 'zdz_private_plain_words', $add );
			remove_filter( 'zdz_private_not_first_names', $add );
			$again();
		};
	}

	private static function by_router( string $role, array $msgs, array $request, array $ctx ) {
		foreach ( $msgs as $i => $m ) {
			foreach ( $m['content'] as $j => $p ) {
				unset( $msgs[ $i ]['content'][ $j ]['url'] );   // an address is the gateway's; the router takes the bytes
			}
		}
		$req = array( 'system' => (string) ( $request['system'] ?? '' ) . self::NOTE, 'system_company' => true, 'messages' => $msgs );
		if ( ! empty( $request['max_output'] ) ) {
			$req['max_output'] = (int) $request['max_output'];
		}
		foreach ( array( 'plain', 'sums', 'drop', 'checked' ) as $k ) {   // what an outside provider may be told, and whether names come back
			if ( ! empty( $request[ $k ] ) ) {
				$req[ $k ] = $request[ $k ];
			}
		}
		$t0   = microtime( true );
		$span = (float) ( null === $ctx['seconds'] ? self::WAIT_S : max( 1, (float) $ctx['seconds'] ) );
		$c    = array( 'caller' => (string) $ctx['caller'], 'user_id' => (int) $ctx['user_id'], 'deadline' => $t0 + $span );
		$r    = self::$router ? call_user_func( self::$router, $role, $req, $c ) : ZDZ_Core_LLM::ask( $role, $req, $c );
		if ( ! is_array( $r ) ) {
			$d    = is_wp_error( $r ) ? $r->get_error_data() : array();
			$d    = is_array( $d ) ? $d : array();
			$kind = (string) ( $d['kind'] ?? 'other' );
			$slow = 'refused_time' === $kind || ( 'network' === $kind && microtime( true ) - $t0 >= 0.75 * $span );
			if ( $slow || ! is_wp_error( $r ) ) {
				return self::failed( $slow ? 'slow' : 'other', 'router' );
			}
			$map = array(
				'refused_kiosk' => 'kiosk', 'refused_month' => 'budget', 'refused_budget' => 'none', 'refused_model' => 'none', 'refused_prices' => 'none', 'refused_ledger' => 'ledger',
				'refused_coder' => 'coder', 'auth' => 'key', 'wrong_workspace' => 'key', 'network' => 'net', 'overloaded' => 'busy', 'rate_limited' => 'busy', 'server' => 'busy', 'empty' => 'bad',
			);
			return self::failed( $map[ $kind ] ?? 'other', 'router', (int) ( $d['status'] ?? 0 ), (string) $r->get_error_message() );   // the router's own sentence is ours, never the provider's
		}
		return array(
			'text'  => (string) ( $r['text'] ?? '' ),
			'model' => (string) ( $r['model'] ?? '' ),
			'usd'   => (float) ( $r['usd'] ?? 0 ),
			'cut'   => 'max_tokens' === (string) ( $r['stop'] ?? '' ),
			'coded' => (int) ( $r['coded_count'] ?? 0 ),
		);
	}

	/** One part of the words, coded as the router codes it: the second pass keeps the codes made and looks once more. */
	private static function code( $coder, string $text, bool $company ): string {
		if ( '' === $text ) {
			return '';
		}
		$o = $company ? array( 'company' => true ) : array();
		return (string) $coder->encode( (string) $coder->encode( $text, null, false, null, $o ), null, true, null, $o );
	}

	private static function by_gateway( string $role, array $msgs, array $request, array $ctx, $coder ) {
		if ( method_exists( $coder, 'new_request' ) ) {
			$coder->new_request();   // one code for a detail within this question, another in the next
		}
		$held      = new ZDZ_LLM_Stand_Ins();
		$opts      = array( 'plain' => (array) ( $request['plain'] ?? array() ), 'sums' => ! empty( $request['sums'] ) );
		$system    = $held->hide( self::code( $coder, (string) ( $request['system'] ?? '' ) . self::NOTE, true ), array( 'company' => true ) + $opts );
		if ( null === $system ) {
			return self::failed( 'coder', 'gateway' );
		}
		$coded     = ZDZ_Core_LLM::count_codes( $system );
		$allowed_c = ZDZ_Private::codes( $system );
		$allowed_e = ZDZ_Private::sealed_codes( $system );
		foreach ( $msgs as $i => $m ) {
			foreach ( $m['content'] as $j => $p ) {
				if ( isset( $p['text'] ) ) {
					$t         = self::code( $coder, (string) $p['text'], ! empty( $p['company'] ) );
					$coded    += ZDZ_Core_LLM::count_codes( $t );
					$allowed_c = array_merge( $allowed_c, ZDZ_Private::codes( $t ) );
					$allowed_e = array_merge( $allowed_e, ZDZ_Private::sealed_codes( $t ) );
					$t         = $held->hide( $t, array( 'company' => ! empty( $p['company'] ) || ! empty( $request['checked'] ) ) + $opts );
					if ( null === $t ) {
						return self::failed( 'coder', 'gateway' );
					}
					$msgs[ $i ]['content'][ $j ]['text'] = $t;
				}
			}
		}
		$system .= $held->count() ? ZDZ_LLM_Stand_Ins::NOTE : '';
		$handles = ZDZ_Core_LLM::handles( '', $system, $msgs );
		$sent    = array( array( 'role' => 'system', 'content' => ZDZ_Core_LLM::to_handles( $system, $handles ) ) );
		foreach ( $msgs as $m ) {
			$sent[] = array( 'role' => $m['role'], 'content' => self::gateway_content( $m['content'], $handles ) );
		}
		$model  = self::gateway_model( $ctx );
		$cover  = $request['cover'] ?? null;
		$extra  = (array) ( $request['knobs'] ?? array() );
		unset( $extra['web_search'] );   // a business's words never go to a model that searches the web
		$extra += array( '_caller' => (string) $ctx['caller'], '_role' => $role, '_coded' => $coded + $held->count() + ( $cover instanceof ZDZ_LLM_Cover ? $cover->count() : 0 ) );
		if ( null !== $ctx['seconds'] ) {
			$extra += array( '_budget_s' => max( 1, (int) $ctx['seconds'] ) );
		}
		if ( ! empty( $ctx['one_try'] ) ) {
			$extra['_no_failover'] = true;
		}
		$key    = trim( (string) ( $ctx['key'] ?? '' ) );
		$client = $ctx['client'] ?? null;
		$client = is_object( $client ) ? $client : ( self::$gateway ? call_user_func( self::$gateway, $key, $model ) : new ZDZ_Core_Poe( $key, $model ) );
		$t0     = microtime( true );
		$r      = $client->request( $sent, (float) ( $request['temperature'] ?? 0.0 ), $extra, $model );
		if ( is_wp_error( $r ) ) {
			$d    = $r->get_error_data();
			$d    = is_array( $d ) ? $d : array();
			$code = (string) $r->get_error_code();
			$kind = ZDZ_Core_Poe::failure_kind( $code, (int) ( $d['status'] ?? 0 ), 'zdz_transport' === $code ? (string) $r->get_error_message() : (string) ( $d['body'] ?? '' ), microtime( true ) - $t0, (float) ( $ctx['seconds'] ?? 0 ) );
			return self::failed( $kind, 'gateway', (int) ( $d['status'] ?? 0 ) );
		}
		$text = is_array( $r ) ? (string) ( $r['text'] ?? '' ) : (string) $r;
		if ( '' === trim( $text ) ) {
			return self::failed( 'bad', 'gateway' );
		}
		$stop = is_array( $r ) ? (string) ( $r['data']['choices'][0]['finish_reason'] ?? '' ) : '';
		$text = (string) $coder->from_reader( ZDZ_Core_LLM::from_handles( $text, $handles ), $allowed_c, null, $allowed_e );
		return array(
			'text'  => ! empty( $request['drop'] ) ? ZDZ_LLM_Stand_Ins::gone( $text ) : $held->show( $text, self::reads_like_json( $text, $request ) ),
			'model' => is_array( $r ) ? (string) ( $r['model'] ?? $model ) : $model,
			'usd'   => 0.0,
			'cut'   => 'length' === $stop,
			'coded' => $coded + $held->count(),
		);
	}

	/** A message's parts as the gateway takes them: one text, or a list when there is a picture. */
	private static function gateway_content( array $parts, array $handles ) {
		$out  = array();
		$only = true;
		foreach ( $parts as $p ) {
			$t = (string) ( $p['type'] ?? '' );
			if ( 'text' === $t ) {
				$out[] = array( 'type' => 'text', 'text' => ZDZ_Core_LLM::to_handles( (string) $p['text'], $handles ) );
				continue;
			}
			$url = (string) ( $p['url'] ?? '' );
			if ( '' === $url && '' !== (string) ( $p['data'] ?? '' ) ) {
				$url = 'data:' . ( 'pdf' === $t ? 'application/pdf' : (string) $p['media_type'] ) . ';base64,' . $p['data'];
			}
			if ( '' !== $url ) {
				$out[] = array( 'type' => 'image_url', 'image_url' => array( 'url' => $url ) );
				$only  = false;
			}
		}
		return $only ? implode( "\n\n", array_column( $out, 'text' ) ) : $out;
	}

	/** Is this answer JSON: because its caller says so, or, asked to look, because it reads like it? */
	private static function reads_like_json( string $text, array $request ): bool {
		return 'auto' === ( $request['json'] ?? '' ) ? (bool) preg_match( '/^\s*(?:```(?:json)?\s*)?[\[{]/i', $text ) : ! empty( $request['json'] );
	}

	/** An answer's codes and covers as words, or taken out. */
	private static function words( string $text, array $request, array $ctx, $coder ): string {
		$json  = self::reads_like_json( $text, $request );
		$show  = ! empty( $ctx['show'] );
		$cover = ( $request['cover'] ?? null ) instanceof ZDZ_LLM_Cover ? $request['cover'] : null;
		if ( ! empty( $request['drop'] ) ) {
			$text = (string) preg_replace( '/⟦[ce]:[A-Za-z0-9_\-]*⟧|\[private\]/u', '[private 0]', $text );
			return ( $cover ? $cover : new ZDZ_LLM_Cover() )->drop( $text );
		}
		if ( false !== strpos( $text, ZDZ_Core_LLM::OPEN ) ) {
			$text = (string) preg_replace_callback( '/⟦[ce]:[A-Za-z0-9_\-]*⟧/u', static function ( $m ) use ( $coder, $show, $json ) {
				$w = (string) $coder->decode( $m[0], $show );
				return $json ? ZDZ_LLM_Cover::in_json( $w ) : $w;
			}, $text );
		}
		return $cover ? ( $show ? $cover->show( $text, $json ) : ( new ZDZ_LLM_Cover() )->show( $text, $json ) ) : $text;
	}

	/* ================================================================== said plainly */

	/** Why there is no answer, as a whole sentence. */
	public static function failure_words( string $kind, string $road = '' ): string {
		$gate = 'gateway' === $road;
		switch ( $kind ) {
			case 'none':
				return __( 'The Ai is not set up yet. An administrator sets it up under Zorderz → Credentials and Zorderz → Ai usage.', 'zorderz' );
			case 'coder':
				return __( 'Private details can’t be coded right now, so nothing was sent to the Ai.', 'zorderz' );
			case 'budget':
				return __( 'The Ai’s budget for this month is used up. An administrator can check Zorderz → Ai usage.', 'zorderz' );
			case 'ledger':
				return __( 'The Ai’s spend can’t be read right now, so nothing was sent.', 'zorderz' );
			case 'key':
				return __( 'The Ai refused the site’s key. An administrator can check Zorderz → Credentials.', 'zorderz' );
			case 'points':
				return __( 'The model gateway’s account has nothing left on it.', 'zorderz' );
			case 'slow':
				return __( 'The Ai did not answer in time.', 'zorderz' );
			case 'net':
				return __( 'The Ai could not be reached.', 'zorderz' );
			case 'busy':
				return __( 'The Ai is busy right now. Try again in a minute.', 'zorderz' );
			case 'bad':
				return __( 'The Ai gave no answer that can be used.', 'zorderz' );
			case 'http':
				return $gate ? __( 'The model gateway could not take this question. An administrator can check its model.', 'zorderz' ) : __( 'The Ai could not take this question.', 'zorderz' );
		}
		return __( 'The Ai could not answer.', 'zorderz' );
	}

	private static function failed( string $kind, string $road = '', int $status = 0, string $words = '' ): WP_Error {
		return new WP_Error( 'zdz_road_' . $kind, '' !== $words ? $words : self::failure_words( $kind, $road ), array( 'kind' => $kind, 'via' => $road, 'status' => $status ) );
	}
}
