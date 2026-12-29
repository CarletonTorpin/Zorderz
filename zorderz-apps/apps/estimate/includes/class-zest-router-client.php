<?php
/**
 * ZEST_Router_Client - Estimates' Ai calls through the platform's one Ai router (ZDZ_Core_LLM), with a switch back to
 * the chat gateway's road (ZEST_Poe_Client).
 *
 * It speaks the same provider interface as the gateway client (ZEST_AI_Provider: complete() and parse_json()), so the
 * engine's callers are unchanged. What the router adds is its own: the business's models (Model Registry slots, never a
 * name here), its budgets and caps, and its privacy rule (customer details coded before anything leaves the site, gate
 * codes cut; text comes back coded and is decoded here for the person asking, through ZDZ_Private::for( 'llm' )).
 *
 *   the road   option zest_ai_route: 'router' (the default) or 'gateway'. The router is used only when its class is
 *              there and a primary model is set (decided per call); otherwise, and when an admin chose 'gateway', the
 *              gateway client is used. Customer details are coded and the call counts in the Ai ledger and the monthly
 *              budget on that road too (ZDZ_LLM_Road). A router failure is said as one, never retried on the gateway.
 *   roles      the engine's roles map to the router's: parse and fallback -> extract, classify -> classify, a picture
 *              (vision, transcribe) -> read_document.
 *   pictures   only this site's own uploads, read from disk (never a fetch of an outside address); a picture that can't
 *              be read is an error, never a silent text-only call.
 *   time       one call waits at most 52 seconds (deadline), inside a browser request's limit.
 *   codes      a detail comes back as the code it went out as, and is put back as words, escaped where the answer is JSON.
 *              A code that was not sent, or that nobody could read, never stands on a paper: parse_json() empties the
 *              customer's field it is in, puts the words' own phone, email address or street there when they hold exactly
 *              one, and takes it out of a line or a note (ZDZ_Private_Codes, for both roads).
 *
 * The caller row 'estimate-creator' is in ZDZ_Core_LLM::CALLERS (it may send pictures on read_document).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Router_Client implements ZEST_AI_Provider {

	const ROUTE_OPT = 'zest_ai_route';
	const CALLER    = 'estimate-creator';
	const WAIT_S    = 52;

	/** @var ZEST_Poe_Client the gateway road */
	private $gateway;

	/** @var bool what the Ai wrote is decoded whole, whoever is signed in (whole()) */
	private static $whole = false;

	/** @var string the words of the last call, for contacts_again(); never kept, never logged */
	private $said = '';

	/**
	 * Run $work with what the Ai writes decoded whole, whoever is signed in: for words that are kept in this app and not
	 * shown to the person asking (a Privacy View account's own dictation, read for its test estimate).
	 */
	public static function whole( callable $work ) {
		self::$whole = true;
		try {
			return $work();
		} finally {
			self::$whole = false;
		}
	}

	/** Is what the Ai wrote decoded for this reader? Not for an account in Privacy View, but in whole(). */
	public static function shows(): bool {
		return self::$whole || ! ( class_exists( 'ZDZ_Privacy_View' ) && ZDZ_Privacy_View::is_on( (int) get_current_user_id() ) );
	}

	public function __construct( $gateway = null ) {
		$this->gateway = $gateway instanceof ZEST_AI_Provider ? $gateway : new ZEST_Poe_Client();
	}

	/** The provider the engine uses. It decides per call, so a theme loaded after this app is still seen. */
	public static function provider(): ZEST_AI_Provider {
		return new self();
	}

	/** Is the router the road now? The option allows it, its class is there, and a primary model is set. */
	public function use_router(): bool {
		$route = function_exists( 'get_option' ) ? (string) get_option( self::ROUTE_OPT, 'router' ) : 'router';
		if ( 'gateway' === $route || ! class_exists( 'ZDZ_Core_LLM' ) || ! method_exists( 'ZDZ_Core_LLM', 'ask' ) || ! class_exists( 'ZDZ_Private' ) ) {
			return false;
		}
		$m = method_exists( 'ZDZ_Core_LLM', 'models' ) ? (array) ZDZ_Core_LLM::models() : array();
		return '' !== (string) ( $m['primary'] ?? '' );
	}

	public function is_configured(): bool {
		return $this->use_router() || $this->gateway->is_configured();
	}

	public static function role( string $engine_role, bool $pictures ): string {
		if ( $pictures ) {
			return 'read_document';
		}
		return 'extract';
	}

	/** A picture from this site's uploads as { media_type, data } (base64), or null. */
	public static function picture( string $url ): ?array {
		if ( ! function_exists( 'attachment_url_to_postid' ) || ! function_exists( 'get_attached_file' ) ) {
			return null;
		}
		$id   = (int) attachment_url_to_postid( $url );
		$path = $id > 0 ? (string) get_attached_file( $id ) : '';
		if ( '' === $path || ! is_readable( $path ) || filesize( $path ) > 8 * 1024 * 1024 ) {
			return null;
		}
		$mt = function_exists( 'mime_content_type' ) ? (string) mime_content_type( $path ) : '';
		if ( ! in_array( $mt, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true ) ) {
			return null;
		}
		$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- a local upload, read once
		return false === $raw ? null : array( 'media_type' => $mt, 'data' => base64_encode( $raw ) );
	}

	/** The engine's messages as the router's request: { system, messages }; pictures on the last user message. */
	public static function request( array $messages, array $images ): ?array {
		$system = '';
		$out    = array();
		foreach ( $messages as $m ) {
			$role    = (string) ( $m['role'] ?? 'user' );
			$content = $m['content'] ?? '';
			if ( 'system' === $role ) {
				$system .= ( '' !== $system ? "\n\n" : '' ) . ( is_string( $content ) ? $content : '' );
				continue;
			}
			$out[] = array( 'role' => 'assistant' === $role ? 'assistant' : 'user', 'content' => is_string( $content ) ? $content : '' );
		}
		if ( $images ) {
			$parts = array();
			foreach ( $images as $url ) {
				$p = self::picture( (string) $url );
				if ( null === $p ) {
					return null;
				}
				$parts[] = array( 'type' => 'image' ) + $p;
			}
			for ( $i = count( $out ) - 1; $i >= 0; $i-- ) {
				if ( 'user' === $out[ $i ]['role'] ) {
					$out[ $i ]['content'] = array_merge( array( array( 'type' => 'text', 'text' => (string) $out[ $i ]['content'] ) ), $parts );
					break;
				}
			}
		}
		return array( 'system' => $system, 'messages' => $out );
	}

	public function complete( array $messages, array $opts = array() ): array {
		$this->said = '';
		foreach ( $messages as $m ) {
			$this->said .= 'user' === ( $m['role'] ?? '' ) && is_string( $m['content'] ?? null ) ? $m['content'] . "\n" : '';
		}
		if ( ! $this->use_router() ) {
			return $this->gateway->complete( $messages, $opts );
		}
		$out    = array( 'ok' => false, 'text' => '', 'error' => '', 'raw' => array() );
		$images = ! empty( $opts['images'] ) && is_array( $opts['images'] ) ? array_values( $opts['images'] ) : array();
		$req    = self::request( $messages, $images );
		if ( null === $req ) {
			$out['error'] = __( 'A photo could not be read for the Ai. Try the photo again, or ask an admin to switch the Ai road.', 'zorderz' );
			return $out;
		}
		try {
			$ans = ZDZ_Core_LLM::ask( self::role( (string) ( $opts['role'] ?? 'parse' ), (bool) $images ), $req, array(
				'caller'   => self::CALLER,
				'user_id'  => (int) get_current_user_id(),
				'deadline' => time() + self::WAIT_S,
			) );
		} catch ( \Throwable $e ) {
			$out['error'] = __( 'The Ai isn\'t reachable just now.', 'zorderz' );
			return $out;
		}
		if ( is_wp_error( $ans ) ) {
			$out['error'] = (string) $ans->get_error_message();
			return $out;
		}
		if ( ! is_array( $ans ) || ! is_string( $ans['text'] ?? null ) ) {
			$out['error'] = __( 'The Ai sent no answer.', 'zorderz' );
			return $out;
		}
		$out['ok']   = true;
		$out['text'] = self::in_words( (string) $ans['text'], self::shows() );
		$out['raw']  = array( 'model' => (string) ( $ans['model'] ?? '' ), 'usd' => (float) ( $ans['usd'] ?? 0 ) );
		return $out;
	}

	/** Each code as the words it stands for; inside a JSON answer escaped, so that a name with a quotation mark leaves it whole. */
	private static function in_words( string $coded, bool $show ): string {
		$coder = ZDZ_Private::for( 'llm' );
		if ( 1 === preg_match( '/^\s*(?:```(?:json)?\s*)?[\[{]/i', $coded ) ) {
			$coded = (string) preg_replace_callback( '/\x{27E6}[ce]:[A-Za-z0-9_\-]*\x{27E7}/u', static function ( $m ) use ( $coder, $show ) {
				$j = wp_json_encode( (string) $coder->decode( $m[0], $show ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
				return is_string( $j ) ? substr( $j, 1, -1 ) : $m[0];
			}, $coded );
		}
		return (string) $coder->decode( $coded, $show );
	}

	public function parse_json( string $response ): ?array {
		$j = class_exists( 'ZDZ_Core_LLM' ) && method_exists( 'ZDZ_Core_LLM', 'parse_json' ) ? ZDZ_Core_LLM::parse_json( $response ) : json_decode( $response, true );
		return is_array( $j ) ? $this->without_codes( $j ) : null;
	}

	/** What the Ai wrote, without the codes nobody could read, and its customer with what the words themselves say. */
	private function without_codes( array $answer ): array {
		if ( ! class_exists( 'ZDZ_Private_Codes' ) ) {
			return $answer;
		}
		$was  = is_array( $answer['customer'] ?? null ) ? $answer['customer'] : null;
		$out  = ZDZ_Private_Codes::without( $answer );
		if ( null !== $was ) {
			$out['customer'] = self::one_name( $this->contacts_again( $out['customer'], $was ) );
		}
		return $out;
	}

	/** One code stands for a whole name: written as the first name too, it is split later as any whole name is. */
	private static function one_name( array $c ): array {
		$first = is_string( $c['first_name'] ?? null ) ? trim( $c['first_name'] ) : '';
		$last  = is_string( $c['last_name'] ?? null ) ? trim( $c['last_name'] ) : '';
		$name  = is_string( $c['name'] ?? null ) ? trim( $c['name'] ) : '';
		if ( '' === $name && '' !== $first . $last ) {
			$c['name'] = $name = trim( $first . ' ' . $last );
		}
		if ( '' !== $first && '' === $last && $first === $name && 1 === preg_match( '/\s/u', $first ) ) {
			$c['first_name'] = '';
		}
		return $c;
	}

	/**
	 * A phone number, email address or street that came back as a code nobody could read is taken from the words themselves, when
	 * they hold exactly one of its kind. $was: the customer as the Ai wrote it. A field the Ai left empty stays empty.
	 */
	private function contacts_again( array $c, array $was ): array {
		$lost = array();
		foreach ( array( 'phone', 'email', 'street' ) as $k ) {
			if ( '' === ( $c[ $k ] ?? '' ) && is_string( $was[ $k ] ?? null ) && '' !== trim( $was[ $k ] ) ) {
				$lost[] = $k;
			}
		}
		if ( ! $lost || '' === trim( $this->said ) || ! self::shows() || ! class_exists( 'ZDZ_Private' ) ) {
			return $c;
		}
		$found = array();
		$coder = ZDZ_Private::for( 'llm' );
		foreach ( ZDZ_Private::sealed_codes( (string) $coder->encode( $this->said ) ) as $code ) {   // the coder finds them as it found them on the way out
			$v = trim( (string) $coder->open( $code ) );
			$n = (string) preg_replace( '/\s?(?:x|ext\.?|extension)\s?\d{1,5}$/iu', '', $v );   // a phone number without its extension
			$k = false !== strpos( $v, '@' ) ? 'email' : ( ! preg_match( '/\p{L}{2}/u', $n ) && strlen( (string) preg_replace( '/\D/', '', $n ) ) >= 7 ? 'phone' : ( preg_match( '/\d/', $v ) && preg_match( '/\p{L}{2}/u', $v ) && false === strpos( $v, '://' ) ? 'street' : '' ) );
			if ( '' !== $k ) {
				$found[ $k ][ strtolower( (string) preg_replace( 'phone' === $k ? '/\D/' : '/\s+/', '', 'phone' === $k ? $n : $v ) ) ] = $v;
			}
		}
		foreach ( $lost as $k ) {
			if ( 1 === count( $found[ $k ] ?? array() ) ) {
				$c[ $k ] = reset( $found[ $k ] );
			}
		}
		return $c;
	}
}
