<?php
/**
 * ZEST_AI_Provider — the estimate module's provider seam.
 *
 * The estimate flow talks to an AI gateway through this interface so the concrete
 * client can be swapped without touching the engine: the platform's Ai router
 * (ZEST_Router_Client) or the theme's chat gateway (ZEST_Poe_Client).
 *
 * @package Zorderz\Estimate
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ZEST_AI_Provider {

	/**
	 * Complete a chat/vision request.
	 *
	 * @param array $messages Provider-neutral message array.
	 * @param array $opts     { role:string, images:array, json:bool, timeout:int, extra:array }
	 * @return array{ ok:bool, text:string, error:string, raw:array }
	 */
	public function complete( array $messages, array $opts = array() ): array;

	/** True when the provider has usable credentials. */
	public function is_configured(): bool;
}
