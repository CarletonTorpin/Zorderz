<?php
/**
 * Leads: an Ai step inside a request that will be ended whatever happens, and a product filter without the Ai.
 *
 *   in time      a call waits at most what is left; with too little left none is made; a fallback model is only asked when
 *                there is time for it;
 *   out loud     a failed call throws: "no answer" is never read as "nothing matches";
 *   fair         a call we cut short ourselves does not count against the service, one it failed does;
 *   on its own   with no Ai behind it, the person's own single words match as whole words, but not the words a business
 *                says are too general.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-leads-ai.php
 */

require __DIR__ . '/support/leads-groups-harness.php';

require __DIR__ . '/support/leads-ai-kernel.php';

leads_harness_load( array( 'interface-zl-crm-port.php', 'class-zl-admin.php', 'class-zl-poe-client.php', 'class-zl-lead-generator.php' ) );
leads_ai_gateway_only();
$service = 'leads_ai';
$fresh   = function () use ( $service ) {
	ZL_Poe_Client::set_deadline( null );
	Leads_Ai_Gateway::$asked  = array();
	Leads_Ai_Gateway::$answer = 'ok';
	Zdz_Service_Breaker::record_success( $service );
};
/** Ask once; the answer, or what was thrown. */
$ask = function ( array $http = array(), array $extra = array() ) {
	try {
		return ( new ZL_Poe_Client() )->query( 'Hello', 'a-model', 'Be brief.', null, $extra, $http );
	} catch ( Exception $e ) {
		return 'THROWN ' . $e->getMessage();
	}
};
$within = function ( $lo, $hi, $n ) { return is_int( $n ) && $n >= $lo && $n <= $hi; };

/* ── how long a call may take ── */
$fresh();
same( array( null, null ), array( ZL_Poe_Client::seconds_left(), ZL_Poe_Client::call_seconds() ), 'no deadline, no limit: a person is waiting for it themselves' );
same( array( 15, 45, 180 ), array( ZL_Poe_Client::call_seconds( array( 'timeout' => 3 ) ), ZL_Poe_Client::call_seconds( array( 'timeout' => 45 ) ), ZL_Poe_Client::call_seconds( array( 'timeout' => 9000 ) ) ), 'a caller\'s own limit, inside sensible bounds' );
ZL_Poe_Client::set_deadline( microtime( true ) + 70.5 );
ok( $within( 69, 70, ZL_Poe_Client::call_seconds() ), 'what is left of the request', ZL_Poe_Client::call_seconds() );
same( 30, ZL_Poe_Client::call_seconds( array( 'timeout' => 30 ) ), 'or the caller\'s limit, where that is shorter' );
ok( $within( 69, 70, ZL_Poe_Client::call_seconds( array( 'timeout' => 120 ) ) ), 'never past the deadline' );
ZL_Poe_Client::set_deadline( microtime( true ) + 9000 );
same( 180, ZL_Poe_Client::call_seconds(), 'and never longer than one call may ever take' );
foreach ( array( 14, 0, -40 ) as $s ) {
	ZL_Poe_Client::set_deadline( microtime( true ) + $s );
	same( 0, ZL_Poe_Client::call_seconds( array( 'timeout' => 60 ) ), "with {$s} seconds left none is worth making" );
}
ZL_Poe_Client::set_deadline( 'soon' );
same( null, ZL_Poe_Client::seconds_left(), 'a deadline is a time' );

/* ── what the gateway is told ── */
same( array(), ZL_Poe_Client::limits( null ), 'no limit: as ever' );
same( array( '_no_failover' => true ), ZL_Poe_Client::limits( null, true ), 'one try: no fallback model' );
same( array( '_budget_s' => 40, '_no_failover' => true ), ZL_Poe_Client::limits( 40 ), 'little time: all of it for the first model' );
same( array( '_budget_s' => 75 ), ZL_Poe_Client::limits( 90 ), 'enough time: some is kept for the fallback' );
same( array( '_budget_s' => 90, '_no_failover' => true ), ZL_Poe_Client::limits( 90, true ), 'or none, when the caller wants one try' );
$fresh();
same( 'ok', $ask( array( 'timeout' => 40, 'retries' => 1 ), array( 'thinking_budget' => 5, 'web_search' => false ) ), 'an answer' );
$c = Leads_Ai_Gateway::last();
same( array( array( 'thinking_budget' => 5, '_budget_s' => 40, '_no_failover' => true ), 'a-model', array( 'system', 'user' ) ), array( $c['extra'], $c['model'], array_column( $c['messages'], 'role' ) ), 'is asked for with its limits, and never with a web search' );
$ask();
same( array(), Leads_Ai_Gateway::last()['extra'], 'a person\'s own call goes as it always did' );

/* ── a failure is a failure ── */
$fresh();
Leads_Ai_Gateway::$answer = new WP_Error( 'http', 'cURL error 28: Operation timed out after 40001 ms' );
same( 'THROWN Ai error: The Ai did not answer in time.', $ask( array( 'timeout' => 40 ) ), 'a call that ran out of time throws' );
same( array( true, true, false ), array( ZL_Poe_Client::is_timeout( 'cURL error 28' ), ZL_Poe_Client::is_timeout( $ask( array( 'timeout' => 40 ) ) ), ZL_Poe_Client::is_timeout( 'HTTP 500' ) ), 'and can be told apart' );
for ( $i = 0; $i < 6; $i++ ) {
	$ask( array( 'timeout' => 40 ) );
}
same( false, Zdz_Service_Breaker::is_open( $service ), 'calls we cut short ourselves say nothing about the service' );
delete_option( 'zdz_model_slot_planner' );
$n = count( Leads_Ai_Gateway::$asked );
for ( $i = 0; $i < 6; $i++ ) {
	try {
		( new ZL_Poe_Client() )->query( 'Hello' );
		ok( false, 'a question with nobody to ask is a failure' );
	} catch ( Exception $e ) {
		ok( false !== strpos( $e->getMessage(), 'The Ai is not set up yet.' ), 'and says that nothing is set up', $e->getMessage() );
	}
}
same( array( false, $n ), array( Zdz_Service_Breaker::is_open( $service ), count( Leads_Ai_Gateway::$asked ) ), 'nor does a model nobody has chosen yet' );
leads_ai_gateway_only();
Leads_Ai_Gateway::$answer = new WP_Error( 'http', 'cURL error 28: Operation timed out after 180000 ms' );
for ( $i = 0; $i < 6; $i++ ) {
	$ask();
}
same( true, Zdz_Service_Breaker::is_open( $service ), 'a service that does not answer in its own time is paused' );
$n = count( Leads_Ai_Gateway::$asked );
same( array( 'THROWN Ai service temporarily paused (circuit breaker open).', $n ), array( $ask(), count( Leads_Ai_Gateway::$asked ) ), 'and is not asked again' );
$fresh();
ZL_Poe_Client::set_deadline( microtime( true ) + 5 );
ok( ZL_Poe_Client::is_timeout( $ask() ) && array() === Leads_Ai_Gateway::$asked, 'with no time left the call is not made, and says why' );
same( false, Zdz_Service_Breaker::is_open( $service ), 'which nobody is blamed for' );

/* ── many at once ── */
$many = array( array( 'id' => 'a', 'prompt' => 'One' ), array( 'id' => 'b', 'prompt' => 'Two' ) );
$r    = ( new ZL_Poe_Client() )->query_each( $many );
ok( array( 'a', 'b' ) === array_keys( $r ) && '' === $r['a']['text'] && ZL_Poe_Client::is_timeout( $r['a']['error'] ), 'with no time left each one fails, and none is lost', $r );
ZL_Poe_Client::set_deadline( microtime( true ) + 100.5 );
$r = ( new ZL_Poe_Client() )->query_each( $many );
ok( 'ok' === $r['b']['text'] && $within( 84, 85, Leads_Ai_Gateway::last()['extra']['_budget_s'] ?? null ), 'else each is told what is left', Leads_Ai_Gateway::last()['extra'] );

/* ── a product filter, with the Ai and without ── */
$fresh();
$gen = new ZL_Lead_Generator();
$gen_poe = function ( $on ) use ( $gen ) {
	$p = new ReflectionProperty( 'ZL_Lead_Generator', 'poe' );
	$p->setAccessible( true );
	$p->setValue( $gen, $on ? new ZL_Poe_Client() : null );
};
leads_ai_customers( array( 21 => 'Alex Example' ) );   // an outside service is asked only while the site knows its customers by name
$names = array( 'Desk lamp', 'Clamp', 'Table' );
$gen_poe( true );
Leads_Ai_Gateway::$answer = "1\nKEYWORDS: desk lamp, floor lamp";
$f = $gen->ai_expand_product_filter_from_names( $names, 'Lamps, lighting', 60 );
same( array( true, array( 'desk lamp' ), array( 'lamps', 'lighting' ), array( 'lamps', 'lighting', 'desk lamp', 'floor lamp' ) ), array( $f['ai_used'], $f['matched_names'], $f['raw_keywords'], array_values( $f['keywords'] ) ), 'the Ai widens the filter; the person\'s own words are kept beside it' );
same( 45, Leads_Ai_Gateway::last()['extra']['_budget_s'], 'inside the time it was given' );
$n = count( Leads_Ai_Gateway::$asked );
$f = $gen->ai_expand_product_filter_from_names( $names, 'lamp', 9 );
same( array( false, true, true, array( 'lamp' ), $n ), array( $f['ai_used'], $f['timed_out'], $f['no_time'], $f['raw_keywords'], count( Leads_Ai_Gateway::$asked ) ), 'too little time: not asked' );
Leads_Ai_Gateway::$answer = new WP_Error( 'http', 'cURL error 28: Operation timed out' );
$f = $gen->ai_expand_product_filter_from_names( $names, 'lamp', 40 );
same( array( false, true, false, array() ), array( $f['ai_used'], $f['timed_out'], isset( $f['no_time'] ), $f['matched_names'] ), 'an answer that did not come in time: the search goes on without it' );
Leads_Ai_Gateway::$answer = new WP_Error( 'http', 'HTTP 500', array( 'status' => 500 ) );
same( false, $gen->ai_expand_product_filter_from_names( $names, 'lamp', 40 )['timed_out'], 'a fault is not a timeout' );
$gen_poe( false );
$f = $gen->ai_expand_product_filter_from_names( $names, 'lamp, table; Shade/', 40 );
same( array( false, array( 'lamp', 'table', 'shade' ) ), array( $f['ai_used'], $f['raw_keywords'] ), 'no Ai set up: the person\'s own words' );

$bought = function ( $line ) { return array( 'purchase_summary' => '', 'purchase_history' => json_encode( array( array( 'name' => $line, 'description' => '' ) ) ) ); };
$own    = array( 'matched_names' => array(), 'keywords' => array( 'lamp' ), 'raw_keywords' => array( 'lamp' ), 'ai_used' => false );
foreach ( array( 'Desk Lamp' => true, 'Lamps, set of 3' => true, 'lamp-shade' => true, 'Clamp' => false, 'Lampoon' => false, 'Table' => false ) as $line => $want ) {
	same( $want, $gen->matches_product_filter( $bought( $line ), $own ), "without the Ai, \"lamp\" and \"{$line}\"" );
}
same( true, $gen->matches_product_filter( $bought( 'Two glasses' ), array( 'keywords' => array( 'glass' ), 'raw_keywords' => array( 'glass' ), 'ai_used' => false ) ), 'a plural in "es"' );
same( true, $gen->matches_product_filter( $bought( 'Desk Lamp' ), 'lamp' ), 'a plain filter is the person\'s own words too' );
same( false, $gen->matches_product_filter( $bought( 'Desk Lamp' ), array( 'ai_used' => true ) + $own ), 'with the Ai\'s own list, a bare single word is still not enough' );
same( true, $gen->matches_product_filter( $bought( 'Desk Lamp, brass' ), array( 'keywords' => array( 'desk lamp' ), 'ai_used' => true ) + $own ), 'a phrase is' );
same( false, $gen->matches_product_filter( $bought( 'Desk Lamp' ), array_diff_key( $own, array( 'raw_keywords' => 1 ) ) ), 'a filter saved without the person\'s own words is read as it always was' );
add_filter( 'zl_general_product_words', function () { return array( 'Lamp' ); } );
same( false, $gen->matches_product_filter( $bought( 'Desk Lamp' ), $own ), 'a word the business says is too general is not enough alone' );
same( true, $gen->matches_product_filter( $bought( 'Desk Lamp' ), array( 'keywords' => array( 'lamp', 'desk' ), 'raw_keywords' => array( 'lamp', 'desk' ) ) + $own ), 'its other words are' );
remove_all_filters( 'zl_general_product_words' );
same( array( false, false, false, true, true ), array(
	ZL_Lead_Generator::has_whole_word( 'a tv', array( 'tv' ) ),
	ZL_Lead_Generator::has_whole_word( 'desk lamp', array( 'desk lamp' ) ),
	ZL_Lead_Generator::has_whole_word( 'x', array() ),
	ZL_Lead_Generator::has_whole_word( 'une crêpe', array( 'crêpe' ) ),
	ZL_Lead_Generator::has_whole_word( "desk lamp \xC3", array( 'lamp' ) ),
), 'two letters, a phrase, nothing; an accent; a cut-off character' );
same( array( false, true ), array( ZL_Lead_Generator::has_whole_word( 'a+b (c)', array( '.*' ) ), ZL_Lead_Generator::has_whole_word( 'type a+b.', array( 'a+b' ) ) ), 'a word is never a pattern' );

/* ── half a piece is half a piece ── */
$inv = static function ( ...$lines ): array { return array( array( 'create_date' => '2026-01-05', 'amount' => array( 'amount' => '500.00' ), 'lines' => array_map( static function ( $l ) { return array( 'name' => $l[0], 'description' => '', 'amount' => array( 'amount' => '100.00' ) ) + ( array_key_exists( 1, $l ) ? array( 'qty' => $l[1] ) : array() ); }, $lines ) ) ); };
$h   = $gen->parse_purchase_history( $inv( array( 'Floor lamp', '2.5' ), array( 'Desk lamp', '0.5' ), array( 'Table', '3' ), array( 'Shelf' ), array( 'Chair', '0' ) ) );
same( array( 2.5, 0.5, 3, 1, 0 ), array_column( $h['items'], 'qty' ), 'a quantity is kept as it was billed; a line that states none is one' );
same( 'Floor lamp (x2.5), Desk lamp (x0.5), Table (x3), Shelf, Chair', $h['summary'], 'and said so' );
add_filter( 'zl_product_categories', $kinds = static function () { return array( 'Lamps' => array( 'lamp' ), 'Tables' => array( 'table' ), 'Chairs' => array( 'chair' ) ); } );
same( array( 'Lamps' => 3, 'Tables' => 3, 'Chairs' => 1 ), $gen->infer_product_counts( $h['items'] ), 'two and a half and a half are three' );
same( array( 'Lamps' => 2.5 ), $gen->infer_product_counts( array_slice( $h['items'], 0, 1 ) ), 'and two and a half alone' );
$name = ( new ReflectionMethod( 'ZL_Lead_Generator', 'build_smart_description' ) );
$name->setAccessible( true );
same( 'Call Alex Example (bought: 2.5 Lamps)', $name->invoke( $gen, 'Alex Example', json_encode( array_slice( $h['items'], 0, 1 ) ), '' ), 'in the lead\'s name' );
$note = ( new ReflectionMethod( 'ZL_Lead_Generator', 'purchase_lines' ) );
$note->setAccessible( true );
same( array( '- 2026-01-05: Floor lamp (x2.5), $100.00', '- 2026-01-05: Desk lamp (x0.5), $100.00' ), array_map( static function ( $l ) { return str_replace( '$100,', '$100.', $l ); }, $note->invoke( null, array_slice( $h['items'], 0, 2 ) ) ), 'and in its note' );
remove_all_filters( 'zl_product_categories' );

leads_harness_done( 'the Ai step and the words a filter falls back on' );
