<?php
/**
 * ZEST_Poe_Client — the estimate module's AI provider, wrapping the theme's shared
 * ZDZ_Core_Poe connection (one registered gateway, not a private key).
 *
 * A call names the ROLE it needs ('parse' | 'fallback'), and zest_ai_model() (the filter
 * `zdz_ai_model_role`) says which model plays it; with no answer the theme client uses its
 * own default model.
 *
 * It is the road while the site's Ai router has no model, or where an administrator chose the gateway
 * (ZEST_Router_Client decides per call).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZEST_Poe_Client implements ZEST_AI_Provider {

	private $core     = null;
	private $injected = null;

	/**
	 * @param ZDZ_Core_Poe|null $core Optional pre-built core client (tests). Otherwise the
	 *   theme connection is resolved LAZILY on first use — this object is constructed at
	 *   plugins_loaded, before the theme's functions.php defines ZDZ_Core_Poe.
	 */
	public function __construct( $core = null ) {
		$this->injected = $core;
	}

	/** Resolve the theme's shared Poe connection on demand (never in the constructor). */
	private function core() {
		if ( null !== $this->core ) {
			return $this->core;
		}
		if ( $this->injected instanceof ZDZ_Core_Poe ) {
			$this->core = $this->injected;
		} elseif ( class_exists( 'ZDZ_Core_Poe' ) ) {
			$this->core = new ZDZ_Core_Poe();
		} else {
			$this->core = false; // resolved-but-absent
		}
		return $this->core;
	}

	public function is_configured(): bool {
		if ( ! $this->core() ) {
			return false;
		}
		$key = class_exists( 'ZDZ_Core_Settings' ) ? ZDZ_Core_Settings::get_poe_api_key() : '';
		if ( '' === (string) $key ) {
			return false;
		}
		// A key without a model answers nothing: what is typed is then read by the catalog alone.
		return ( function_exists( 'zest_ai_model' ) && '' !== (string) zest_ai_model( 'parse' ) ) || ! class_exists( 'ZDZ_Model_Registry' ) || '' !== ZDZ_Model_Registry::base_model();
	}

	/**
	 * Complete a request through the model gateway. Resolves the model from opts['role'] via the
	 * platform filter; an empty result defers to the platform's base model. Supports vision by
	 * image addresses in opts['images']. Customer details are coded before anything leaves and put
	 * back in the answer, and the call counts in the Ai ledger and the monthly budget
	 * (ZDZ_LLM_Road), as on the router's road. Every failure returns a typed error, never a
	 * silently-empty success.
	 */
	public function complete( array $messages, array $opts = array() ): array {
		$out  = array( 'ok' => false, 'text' => '', 'error' => '', 'raw' => array() );
		$core = $this->core();
		if ( ! $core || ! class_exists( 'ZDZ_LLM_Road' ) ) {
			$out['error'] = __( 'The Ai is not available on this site.', 'zorderz' );
			return $out;
		}

		$role   = (string) ( $opts['role'] ?? 'parse' );
		$images = ! empty( $opts['images'] ) && is_array( $opts['images'] ) ? array_filter( array_map( 'strval', $opts['images'] ), 'strlen' ) : array();
		$system = array();
		$said   = array();
		foreach ( $messages as $m ) {
			$text = is_string( $m['content'] ?? '' ) ? (string) ( $m['content'] ?? '' ) : '';
			if ( 'system' === ( $m['role'] ?? '' ) ) {
				$system[] = $text;
			} else {
				$said[] = array( 'role' => (string) ( $m['role'] ?? 'user' ), 'content' => array( array( 'type' => 'text', 'text' => $text ) ) );
			}
		}
		for ( $i = count( $said ) - 1; $i >= 0 && $images; $i-- ) {   // pictures go with the last thing the person said
			if ( 'user' === $said[ $i ]['role'] ) {
				foreach ( $images as $url ) {
					$said[ $i ]['content'][] = array( 'type' => 'image', 'url' => $url );
				}
				break;
			}
		}

		$ans = ZDZ_LLM_Road::ask(
			ZEST_Router_Client::role( $role, (bool) $images ),
			array(
				'system'      => implode( "\n\n", array_filter( $system, 'strlen' ) ),
				'messages'    => $said,
				'temperature' => isset( $opts['temperature'] ) ? (float) $opts['temperature'] : 0.0,
				'knobs'       => (array) ( $opts['extra'] ?? array() ),
				'json'        => 'auto',
			),
			array(
				'caller'  => ZEST_Router_Client::CALLER,
				'user_id' => (int) get_current_user_id(),
				'road'    => 'gateway',
				'client'  => $this->injected instanceof ZDZ_Core_Poe ? $this->injected : null,
				'model'   => function_exists( 'zest_ai_model' ) ? zest_ai_model( $role ) : '',
				'show'    => ZEST_Router_Client::shows(),
			)
		);
		if ( is_wp_error( $ans ) ) {
			$out['error'] = (string) $ans->get_error_message();
			return $out;
		}
		$out['ok']   = true;
		$out['text'] = (string) $ans['text'];
		$out['raw']  = array( 'model' => (string) $ans['model'] );
		return $out;
	}

	/** Parse a JSON object/array out of a model response (delegates to the core client). */
	public function parse_json( string $response ): ?array {
		$core = $this->core();
		if ( $core && method_exists( $core, 'parse_llm_json' ) ) {
			return $core->parse_llm_json( $response );
		}
		if ( preg_match( '/```json\s*(.*?)\s*```/s', $response, $m ) ) {
			return json_decode( $m[1], true );
		}
		if ( preg_match( '/\{.*\}/s', $response, $m ) ) {
			return json_decode( $m[0], true );
		}
		return null;
	}
}
