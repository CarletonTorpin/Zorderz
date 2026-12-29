<?php
/**
 * The kernel behind Leads' questions to the Ai, for the standalone Leads tests (after leads-groups-harness.php): the real
 * coder over the real customer table, the real road, router, ledger and gateway client. Only the two services are played:
 *
 *   Leads_Ai_Gateway   the model gateway. $asked holds what it was asked; $answer is a text, a WP_Error as the gateway
 *                      client gives it, or fn( all the words it was sent ) giving either.
 *   Leads_Ai_Router    the router with a played provider: $asked and $answer the same way.
 *
 * leads_ai_customers() puts customers on the site's books.
 */

const LEADS_AI_KERNEL = array(
	'class-zdz-request-guard.php', 'class-zdz-service-breaker.php', 'class-zdz-business-profile.php', 'class-zdz-model-registry.php',
	'class-zdz-core-poe.php', 'class-zdz-sealed.php', 'class-zdz-private.php', 'llm/class-zdz-llm-provider.php', 'class-zdz-llm-guard.php', 'llm/class-zdz-llm-anthropic.php',
	'llm/class-zdz-llm-openai-compatible.php', 'llm/class-zdz-llm-poe.php', 'llm/class-zdz-llm-fake.php', 'class-zdz-llm-ledger.php', 'class-zdz-core-llm.php',
	'llm/class-zdz-llm-meter.php', 'llm/class-zdz-llm-cover.php', 'llm/class-zdz-llm-road.php',
);
foreach ( LEADS_AI_KERNEL as $f ) {
	require_once LEADS_INC . $f;
}

class Leads_Ai_Gateway extends ZDZ_Core_Poe {
	public static $asked  = array();
	public static $answer = 'ok';
	/** The words of a list of messages. */
	public static function words( array $messages ): string {
		$out = array();
		foreach ( $messages as $m ) {
			$out[] = is_string( $m['content'] ) ? $m['content'] : implode( "\n\n", array_column( $m['content'], 'text' ) );
		}
		return implode( "\n", $out );
	}
	public function request( array $messages, float $temperature = 0.0, array $extra_params = array(), string $model = '' ) {
		$told          = array_filter( $extra_params, static function ( $k ) { return ! in_array( $k, array( '_caller', '_role', '_coded' ), true ); }, ARRAY_FILTER_USE_KEY );
		self::$asked[] = array( 'extra' => $told, 'who' => array_diff_key( $extra_params, $told ), 'model' => $model, 'messages' => $messages, 'words' => self::words( $messages ) );
		return parent::request( $messages, $temperature, $extra_params, $model );
	}
	protected function post( array $body, int $budget_s = 0 ): array {
		$a = self::$answer instanceof Closure ? call_user_func( self::$answer, self::words( $body['messages'] ) ) : self::$answer;
		if ( is_wp_error( $a ) ) {
			$s = (int) ( ( (array) $a->get_error_data() )['status'] ?? 0 );
			return $s ? array( $s, '{"error":{"message":"the service said a name"}}', null ) : array( 0, '', $a );
		}
		return array( 200, (string) json_encode( array( 'choices' => array( array( 'message' => array( 'content' => $a ) ) ) ) ), null );
	}
	public static function last(): array { return end( self::$asked ) ?: array(); }
}
ZDZ_LLM_Road::$gateway = static function ( $key, $model ) { return new Leads_Ai_Gateway( 'example-key', $model ); };

class Leads_Ai_Router extends ZDZ_Core_LLM {
	public static $asked  = array();
	public static $answer = 'ok';
	protected function pause( $seconds ) {}
	protected function provider( array $entry ) {
		return new ZDZ_LLM_Fake( array( static function ( $n ) {
			$words = (string) $n['system'];
			foreach ( $n['messages'] as $m ) {
				$words .= "\n" . implode( "\n\n", array_column( $m['content'], 'text' ) );
			}
			self::$asked[] = array( 'words' => $words, 'max_output' => $n['max_output'] );
			$a             = self::$answer instanceof Closure ? call_user_func( self::$answer, $words ) : self::$answer;
			return is_wp_error( $a ) ? $a : ZDZ_LLM_Fake::answer( $a, array( 'in' => 1000, 'out' => 1000 ) );
		} ) );
	}
}
ZDZ_Core_LLM::set_instance( new Leads_Ai_Router() );

/** Give the gateway its model. */
function leads_ai_gateway_only(): void {
	foreach ( array( 'zdz_model_slot_llm_primary', 'zdz_llm_model_prices', 'zdz_llm_budgets', 'zdz_core_anthropic_api_key', 'zdz_core_anthropic_workspace_id' ) as $o ) {
		delete_option( $o );
	}
	update_option( 'zdz_model_slot_planner', 'example-gateway-1' );
}

/** Set the site's own Ai up. */
function leads_ai_router( float $budget = 5 ): void {
	update_option( 'zdz_model_slot_llm_primary', 'example-large-1' );
	update_option( 'zdz_llm_model_prices', array( 'example-large-1' => array( 3, 3.75, 6, 0.3, 15 ) ) );
	update_option( 'zdz_llm_budgets', array( 'app' => $budget, 'all' => $budget ) );
	update_option( 'zdz_core_anthropic_api_key', 'example-key' );
	update_option( 'zdz_core_anthropic_workspace_id', 'example-workspace' );
}

/** Put these customers on the site's books: id => name. */
function leads_ai_customers( array $customers ): void {
	global $wpdb;
	$wpdb->pdo->query( 'CREATE TABLE IF NOT EXISTS wp_zana_ledger_invoices ( customer_id INTEGER, customer_name TEXT, vis_state INTEGER DEFAULT 0 )' );
	foreach ( $customers as $id => $name ) {
		$wpdb->insert( 'wp_zana_ledger_invoices', array( 'customer_id' => $id, 'customer_name' => $name, 'vis_state' => 0 ) );
	}
	delete_transient( 'zdz_private_names_v1' );
	ZDZ_Private::for( 'llm' )->forget();
	ZDZ_Plain_Words::forget();
}
