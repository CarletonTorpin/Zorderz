<?php
/**
 * ZL_Poe_Client: how Leads asks the Ai. A thin adapter over the platform's one road for an app's
 * question (ZDZ_LLM_Road): the site's Ai router as soon as it is set up (its models, its
 * prices, its monthly budget), else the model gateway, where that is all a site has.
 *
 * WHAT LEAVES THE SITE: never a customer's name, phone number, email or street as
 * written. The road codes what the site's coder knows, on both roads; the lead generator
 * covers what a lead's own row holds (ZDZ_LLM_Cover, passed as 'cover'), and the details
 * are put back into the answer. With no coder nothing is sent. No leads question ever
 * searches the web. Where whoever answers keeps what it is asked, or passes it on (outside()),
 * the lead generator sends only words that are known to be harmless (ZDZ_Plain_Words).
 *
 * The gateway's model is resolved from config (the zl_ai_model option / the model
 * registry's planner slot), empty until somebody chooses one; the router's models are the business's own
 * (Zorderz -> Ai usage).
 *
 * Reliability: each call is routed past Zdz_Service_Breaker (a sick upstream is
 * short-circuited; three consecutive refused keys hit the auth wall WITHOUT tripping the
 * breaker, because that is our config, not a sick upstream) and its cost is observed for
 * Zdz_Request_Guard's adaptive reservation, so a slow Ai batch can't exhaust workers. A
 * used-up budget, a setup that is not finished or a call we cut short ourselves says
 * nothing about the service's health.
 *
 * Time: a host ends a request after a fixed time whatever PHP's own limit says. A
 * background request says when it must be done (set_deadline()), and every call in
 * it waits at most the time left; with too little left none is made, and the
 * caller's own fallback takes over, so the work ends cleanly instead of being cut.
 *
 * CALLERS:
 * - ZL_Lead_Generator::ai_expand_product_filter_from_names()
 * - ZL_Lead_Generator::ai_refine_descriptions()
 * - ZL_Lead_Generator::ai_strict_validate()
 * - ZL_Lead_Generator::ai_batch_summary()
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class ZL_Poe_Client {

    /** This app in the router's table of callers. */
    const CALLER = 'leads';

    /** @var string This app's own copy of the gateway's key, '' where the platform holds one. Never logged or answered. */
    private $api_key;

    /** @var string The gateway's model for this client. May be '' (neutral): resolved from the registry at call time. */
    private $default_bot;

    /** The least time a call is worth making for (the gateway never waits less), in seconds. */
    const MIN_SECONDS = 15;

    /** With this much time, the platform's fallback model may be asked too when the first one fails. */
    const FAILOVER_SECONDS = 60;

    /** The longest any one call waits. */
    const MAX_SECONDS = 180;

    /** @var float|null The Unix time by which this request's Ai calls must be done; null = no limit (a person's own request). */
    private static $deadline = null;

    /** Say when this request's Ai calls must be done (a Unix time); null clears it. */
    public static function set_deadline( $ts ): void {
        self::$deadline = is_numeric( $ts ) ? (float) $ts : null;
    }

    /** Whole seconds left before the deadline, or null when none is set. */
    public static function seconds_left(): ?int {
        return null === self::$deadline ? null : (int) floor( self::$deadline - microtime( true ) );
    }

    /** Does this error say that the answer did not come in time? */
    public static function is_timeout( string $message ): bool {
        return (bool) preg_match( '/timed out|cURL error 28|did not answer in time/i', $message );
    }

    /**
     * How long one call may take: what its caller allows ('timeout'), inside what is left of the request. Null: no limit;
     * 0: too little is left to ask at all.
     */
    public static function call_seconds( array $http = array() ): ?int {
        $own  = isset( $http['timeout'] ) ? max( self::MIN_SECONDS, min( self::MAX_SECONDS, (int) $http['timeout'] ) ) : null;
        $left = self::seconds_left();
        if ( null === $left ) {
            return $own;
        }
        return $left < self::MIN_SECONDS ? 0 : min( $own ?? self::MAX_SECONDS, $left );
    }

    /**
     * Pure. What the gateway is told about a call's time: how long it may wait, and whether the fallback model may be asked too.
     * It may only when there is time left for that second try.
     */
    public static function limits( ?int $seconds, bool $one_try = false ): array {
        if ( null === $seconds ) {
            return $one_try ? array( '_no_failover' => true ) : array();
        }
        if ( $one_try || $seconds < self::FAILOVER_SECONDS ) {
            return array( '_budget_s' => $seconds, '_no_failover' => true );
        }
        return array( '_budget_s' => $seconds - self::MIN_SECONDS );
    }

    /**
     * Constructor.
     *
     * @param string $api_key     This app's own gateway key; used only where the platform holds none.
     * @param string $default_bot The gateway's model; '' resolves from config.
     */
    public function __construct( $api_key = '', $default_bot = '' ) {
        $this->api_key     = (string) $api_key;
        $this->default_bot = (string) $default_bot;
    }

    /** Is anything set up that can answer Leads: the router, or the gateway's key and a model? */
    public static function ready( string $api_key = '', string $model = '' ): bool {
        return class_exists( 'ZDZ_LLM_Road' ) && ZDZ_LLM_Road::ready( 'classify', ( new self( $api_key, $model ) )->context( null, null ) );
    }

    /** Would a question of this kind go to a service that keeps what it is asked, or passes it on? */
    public function outside( string $role = 'classify' ): bool {
        return class_exists( 'ZDZ_LLM_Road' ) && method_exists( 'ZDZ_LLM_Road', 'outside' ) && ZDZ_LLM_Road::outside( $role, $this->context( null, null ) );
    }

    /** Who answers Leads' questions, or what is missing, in words for the settings page. */
    public static function road_words( string $api_key = '', string $model = '' ): string {
        return class_exists( 'ZDZ_LLM_Road' ) ? ZDZ_LLM_Road::road_words( 'classify', ( new self( $api_key, $model ) )->context( null, null ) ) : '';
    }

    /** What the road is told about who asks. */
    private function context( ?int $seconds, $bot ): array {
        return array(
            'caller'  => self::CALLER,
            'user_id' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
            'seconds' => $seconds,
            'model'   => $this->resolve_model( $bot ),
            'key'     => $this->own_key(),
        );
    }

    /** This app's own key, only where the platform holds none. */
    private function own_key(): string {
        $platform = class_exists( 'ZDZ_Core_Settings' ) && method_exists( 'ZDZ_Core_Settings', 'get_poe_api_key' ) ? trim( (string) ZDZ_Core_Settings::get_poe_api_key() ) : '';
        return '' === $platform ? trim( $this->api_key ) : '';
    }

    /** What the platform's breaker and request budget call this service. */
    private function service() {
        return (string) apply_filters( 'zl_ai_service', 'leads_ai' );
    }

    /**
     * Resolve a concrete model handle from an explicit request, then the client
     * default, then the registry, with a neutral empty default. An empty result
     * means the platform's base model; with none configured the road says so
     * rather than asking a model that is not there.
     */
    private function resolve_model( $requested ) {
        $model = $requested ? (string) $requested : $this->default_bot;
        if ( '' === $model && class_exists( 'ZDZ_Model_Registry' ) ) {
            $model = (string) ZDZ_Model_Registry::model_for( 'planner' );
        }
        return $model;
    }

    /**
     * Ask the Ai and return the full text of its answer, the customer's details put back.
     *
     * Throws on any failure, with a sentence a person can act on, so no caller ever reads
     * "no answer" as "nothing matches".
     *
     * @param string|array $prompt        The question: a text (someone's words or data), or parts, each
     *                                    { type: 'text', text, company: true for the app's own instructions }.
     * @param string|null  $bot_name      Optional gateway model (defaults to config).
     * @param string       $system_prompt Optional system instructions (the app's own words).
     * @param float|null   $temperature   Optional temperature, for the gateway (null -> 0.0).
     * @param array        $extra_params  Optional extras for the gateway (thinking_budget ...).
     * @param array        $http          Optional: 'timeout' (seconds) and 'retries' (1 = one try, no fallback model);
     *                                    'role' (the kind of call, default classify), 'cover' (the ZDZ_LLM_Cover whose
     *                                    covers stand in the words), 'drop' (true: covers and codes are taken out of the
     *                                    answer), 'plain' (product words that are no names here), 'sums' (an outside
     *                                    service is not told sums of money and long numbers), 'checked' (everybody
     *                                    was taken out of the words already), 'max_output'.
     * @return string The answer.
     * @throws Exception On any failure, or when no time is left.
     */
    public function query( $prompt, $bot_name = null, $system_prompt = '', $temperature = null, $extra_params = array(), $http = array() ) {
        if ( ! class_exists( 'ZDZ_LLM_Road' ) ) {
            throw new Exception( 'Ai error: the Ai is not available on this site.' );
        }

        $service = $this->service();
        $http    = is_array( $http ) ? $http : array();
        $seconds = self::call_seconds( $http );
        if ( 0 === $seconds ) {
            throw new Exception( 'Ai call not made: timed out (no time left in this request).' );
        }

        // Short-circuit a sick upstream: don't hold a worker on a service that is
        // already paused by the breaker.
        if ( class_exists( 'Zdz_Service_Breaker' ) && Zdz_Service_Breaker::is_open( $service ) ) {
            throw new Exception( 'Ai service temporarily paused (circuit breaker open).' );
        }

        $request = array(
            'system'      => (string) $system_prompt,
            'content'     => is_array( $prompt ) ? $prompt : (string) $prompt,
            'temperature' => null !== $temperature ? (float) $temperature : 0.0,
            // Every leads question carries lead data (purchase history) or works on it, and none
            // needs the web: no leads call searches it.
            'knobs'       => self::without_web( is_array( $extra_params ) ? $extra_params : array() ) + self::limits( $seconds, 1 === (int) ( $http['retries'] ?? 0 ) ),
        );
        foreach ( array( 'cover', 'drop', 'plain', 'sums', 'checked', 'max_output' ) as $k ) {
            if ( isset( $http[ $k ] ) ) {
                $request[ $k ] = $http[ $k ];
            }
        }

        $t      = microtime( true );
        $result = ZDZ_LLM_Road::ask( (string) ( $http['role'] ?? 'classify' ), $request, $this->context( $seconds, $bot_name ) );
        $cost   = microtime( true ) - $t;

        // Feed the enclosing sweep's adaptive reservation (no-op if no budget open).
        if ( class_exists( 'Zdz_Request_Guard' ) ) {
            Zdz_Request_Guard::observe( $service, $cost );
        }

        if ( is_wp_error( $result ) ) {
            $data = $result->get_error_data();
            $kind = is_array( $data ) ? (string) ( $data['kind'] ?? '' ) : '';
            $this->note_failure( $service, $kind, null !== $seconds && $seconds < self::FAILOVER_SECONDS );
            throw new Exception( 'Ai error: ' . $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- caught by the lead generator: written to the server log and returned in JSON that the progress log shows through escapeHtml(); never echoed as HTML.
        }

        if ( class_exists( 'Zdz_Service_Breaker' ) ) {
            Zdz_Service_Breaker::record_success( $service );
        }
        return (string) ( $result['text'] ?? '' );
    }

    /**
     * Drop web_search from a request's extras. A web-searching model turns what it reads into
     * search queries nobody can see, and every leads prompt carries lead data. PURE.
     *
     * @param array $extra Request extras.
     * @return array The extras with no web_search.
     */
    public static function without_web( array $extra ): array {
        if ( array_key_exists( 'web_search', $extra ) ) {
            if ( ! empty( $extra['web_search'] ) && function_exists( 'error_log' ) ) {
                error_log( 'Zorderz Leads: web_search dropped from an Ai call: lead data never goes to a web-searching model.' );
            }
            unset( $extra['web_search'] );
        }
        return $extra;
    }

    /**
     * Tell the breaker about a failure, by its kind (ZDZ_LLM_Road): a refused key hits the AUTH
     * WALL (counted, aborts after the threshold, but does NOT trip the breaker: that is our
     * config, not a sick upstream); a service that is busy, unreachable or too slow is a hard
     * failure. What is ours alone (nothing set up, the month's budget, no coder, the shared
     * device, a call we cut short ourselves) says nothing about the service.
     */
    private function note_failure( $service, string $kind, bool $cut_short ) {
        if ( ! class_exists( 'Zdz_Service_Breaker' ) ) {
            return;
        }
        if ( 'key' === $kind ) {
            Zdz_Service_Breaker::record_auth_failure( $service );
        } elseif ( in_array( $kind, array( 'busy', 'net', 'http', 'bad', 'points' ), true ) || ( 'slow' === $kind && ! $cut_short ) ) {
            Zdz_Service_Breaker::record_failure( $service );
        }
    }

    /**
     * Ask several questions, one after the other. A question that fails is an answer with an error, never a lost one.
     *
     * @param array[] $items Each: { id, prompt, http }, as query() takes them.
     * @return array id => { text:string, error:string }
     */
    public function query_each( array $items ) {
        $out = array();
        foreach ( $items as $i => $it ) {
            $id = (string) ( $it['id'] ?? ( 'i' . $i ) );
            try {
                $out[ $id ] = array( 'text' => $this->query( $it['prompt'] ?? '', null, '', null, array(), $it['http'] ?? array() ), 'error' => '' );
            } catch ( \Throwable $e ) {
                $out[ $id ] = array( 'text' => '', 'error' => $e->getMessage() );
            }
        }
        return $out;
    }
}
