<?php
/**
 * Leads: what the Ai is shown of a customer, and what comes back.
 *
 *   out        no question of a search names a customer: a lead is its number. The words of its purchases carry no name, phone,
 *              e-mail or street as written, whichever road the site has (its own Ai, or only the model gateway), and whether or
 *              not the customer is on the site's books; the gateway, which passes questions on, is told less still;
 *   in         a reason names the customer again, though the model repeats a code, translates it or breaks it over a line; a
 *              short description of a purchase and the summary name nobody; a verdict is read in the ways an Ai writes one;
 *   closed     a filter that is only a name is not asked; nor is an outside service asked anything while the site does not know
 *              its customers by name, or cannot read who they are;
 *   as good    the verdicts, the matched lines and the short descriptions are those the model gave; a product word that is
 *              also somebody's surname is still a product;
 *   counted    every question is one row in the Ai ledger, on both roads; a used-up budget stops the question, says so, and
 *              the search goes on without the Ai.
 *
 * Standalone (its own PHP process). Run: php tests/unit/test-leads-ai-private.php
 */

require __DIR__ . '/support/leads-groups-harness.php';
require __DIR__ . '/support/leads-ai-kernel.php';
leads_harness_load( array( 'interface-zl-crm-port.php', 'class-zl-admin.php', 'class-zl-poe-client.php', 'class-zl-lead-generator.php', 'class-zl-email-words.php' ) );

leads_ai_customers( array( 21 => 'Alex Example', 22 => 'Casey Shelf', 23 => 'Riley Sample' ) );
$gen = new ZL_Lead_Generator();
$p   = new ReflectionProperty( 'ZL_Lead_Generator', 'poe' );
$p->setAccessible( true );

/** Four leads: on the books, on the books with a product for a surname, on nobody's books, and one of two people. */
$bought = static function ( ...$lines ) { return json_encode( array_map( static function ( $l ) { return array( 'name' => $l, 'qty' => 1 ); }, $lines ) ); };
$leads  = array(
	array( 'id' => 11, 'first_name' => 'Alex', 'last_name' => 'Example', 'email' => 'alex@example.com', 'phone' => '(555) 555-0142', 'city' => 'Springfield', 'score' => 90, 'organization' => '',
		'purchase_summary' => 'Table lamps for Alex Example, 14 Oak Street, call 555.555.0142', 'purchase_history' => $bought( 'Table lamp, brass', "Alex's lamp shade, 12 x 24", 'Pick up at Example house' ) ),
	array( 'id' => 12, 'first_name' => 'Casey', 'last_name' => 'Shelf', 'email' => 'casey@example.com', 'phone' => '555-555-0143', 'city' => 'Springfield', 'score' => 80, 'organization' => '',
		'purchase_summary' => 'Shelf, oak (Casey Shelf)', 'purchase_history' => $bought( 'Shelf, oak 12 x 24', 'Table lamp' ) ),
	array( 'id' => 13, 'first_name' => 'Morgan', 'last_name' => 'Placeholder', 'email' => 'mp@example.com', 'phone' => '+1 555 555 0144', 'city' => 'Northtown', 'score' => 70, 'organization' => 'Placeholder Example Co',
		'purchase_summary' => 'PLACEHOLDER, MORGAN: 2 chairs, mp@example.com', 'purchase_history' => $bought( 'Chair for Placeholder Example Co', 'Chair' ) ),
	array( 'id' => 14, 'first_name' => 'Robin & Lee', 'last_name' => 'Sampleton', 'email' => '', 'phone' => '', 'city' => '', 'score' => 60, 'organization' => '',
		'purchase_summary' => 'Robin ordered a table, Lee a lamp', 'purchase_history' => '[]' ),
);
$private = array( 'Alex', 'Casey Shelf', 'Morgan', 'MORGAN', 'Placeholder', 'PLACEHOLDER', 'Robin', 'Lee ', 'Sampleton', 'Oak Street', '0142', '0143', '0144', '@example', 'Example house' );
$clean   = static function ( string $words ) use ( $private ): array {
	return array_values( array_filter( $private, static function ( $w ) use ( $words ) { return false !== strpos( $words, $w ); } ) );
};

/** How a model writes a code it was given. */
$habit = static function ( string $how, string $code ): string {
	switch ( $how ) {
		case 'repeats':    return $code . ', yes, ' . $code;
		case 'drops':      return 'This customer';
		case 'translates': return str_replace( 'private', 'privado', $code );
		case 'splits':     return str_replace( 'private ', "private\n", $code );
	}
	return $code;
};
/** The number a lead of $leads has in a question, by a word of its purchases; 0 when it is not asked about. */
$number_of = static function ( string $words, string $bought ): int { return preg_match( '/^(?:Lead|Item) (\d+):(?:(?!\n(?:Lead|Item) ).)*' . preg_quote( $bought, '/' ) . '/ms', $words, $m ) ? (int) $m[1] : 0; };
update_option( ZDZ_Outside_Ai::OPTION, array( 'towns' => array( 'Springfield' ) ) );

foreach ( array( 'gateway', 'router' ) as $road ) {
	'router' === $road ? leads_ai_router() : leads_ai_gateway_only();
	$outside = 'gateway' === $road;   // the model gateway passes questions on; the site's own Ai is under zero retention
	$at      = 'router' === $road ? 'Leads_Ai_Router' : 'Leads_Ai_Gateway';
	$other   = 'router' === $road ? 'Leads_Ai_Gateway' : 'Leads_Ai_Router';
	$rows    = static function (): int { return (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM wp_zdz_llm_ledger WHERE caller = 'leads'" ); };
	$other::$asked = array();
	ok( ZL_Poe_Client::ready(), "{$road}: something can answer" );
	same( $outside, ( new ZL_Poe_Client() )->outside(), "{$road}: does it keep what it is asked, or pass it on" );
	$p->setValue( $gen, new ZL_Poe_Client() );

	/* ── does each lead fit the filter: a lead is its number, and the answer finds the customer again ── */
	foreach ( array( '%d. %s - %s', 'Lead %d: %s, %s', '- %1$d. Lead %1$d - %2$s: %3$s', "### Lead %d\n**%s** %s", '| %d | %s | %s |' ) as $form ) {
		$at::$asked  = array();
		$at::$answer = static function ( $w ) use ( $form, $number_of ) {
			return sprintf( $form, $number_of( $w, 'brass' ), 'REJECT', 'Lead ' . $number_of( $w, 'brass' ) . ' bought lamps only' ) . "\n" . sprintf( $form, $number_of( $w, '2 chairs' ), 'REJECT', 'chairs only' ) . "\n";
		};
		$r = $gen->ai_strict_validate( $leads, 'shelf' );
		same( array( array( 12, 14 ), array( 11, 13 ), true ), array( $r['passed'], array_column( $r['rejected'], 'id' ), $r['ai_used'] ), "{$road}: the model's verdicts written as \"{$form}\", and one it forgot passes" );
		same( array( 'Alex Example', 'Alex Example bought lamps only', 'chairs only' ), array( $r['rejected'][0]['name'], $r['rejected'][0]['reason'], $r['rejected'][1]['reason'] ), "{$road}: a reason names the customer, not a number" );
		$sent = $at::$asked[0]['words'];
		same( array(), $clean( $sent ), "{$road}: no detail of a customer is sent" );
		ok( false !== strpos( $sent, 'Table lamp, brass' ) && false !== strpos( $sent, '12 x 24' ) && false !== strpos( $sent, 'PRODUCT FILTER: "shelf"' ), "{$road}: what was bought is", $sent );
	}
	// a customer called Shelf, and a search for shelves: on his own invoice an outside service would not be told the word, so he is not asked about, and stays
	same( $outside ? 0 : 2, $number_of( $at::$asked[0]['words'], 'oak' ), "{$road}: a customer called like the product" );
	foreach ( array( 'copies' => 'Alex Example', 'repeats' => 'Alex Example, yes, Alex Example', 'translates' => 'Alex Example', 'splits' => 'Alex Example' ) as $how => $named ) {
		$at::$answer = static function ( $w ) use ( $habit, $how ) { return '1. REJECT - ' . $habit( $how, preg_match( '/\[private \d+\]/', $w, $m ) && false !== strpos( $w, "{$m[0]}'s lamp shade" ) ? $m[0] : ( preg_match( "/(\[private(?: \d+)?\])'s lamp shade/", $w, $m ) ? $m[1] : '' ) ) . " bought lamps only\n"; };
		$r = $gen->ai_strict_validate( $leads, 'shelf' );
		same( $outside ? 'bought lamps only' : "{$named} bought lamps only", $outside ? substr( $r['rejected'][0]['reason'], -17 ) : str_replace( 'Alex', 'Alex Example', str_replace( 'Alex Example', 'Alex', $r['rejected'][0]['reason'] ) ), "{$road}, {$how}: a code comes back as the words, a mark is taken out" );
	}

	/* ── a short description of each purchase ── */
	foreach ( array( 'copies', 'translates', 'splits' ) as $how ) {
		$at::$asked  = array();
		$at::$answer = static function ( $w ) use ( $habit, $how ) {
			return '1. Table lamps for ' . $habit( $how, preg_match( '/^Item 1: .* for (\[private(?: \d+)?\])/m', $w, $m ) ? $m[1] : '' ) . "\nItem 2: Oak shelf\n3. " . $habit( $how, preg_match( '/^Item 3: (\[private(?: \d+)?\])/m', $w, $m ) ? $m[1] : '' ) . "\n";
		};
		$r = $gen->ai_refine_descriptions( $leads );
		if ( ! $outside || 'copies' === $how ) {
			same( array( 'Table lamps', 'Oak shelf', $leads[2]['purchase_summary'], $leads[3]['purchase_summary'] ), array_column( $r, 'purchase_summary' ), "{$road}, {$how}: names nobody; a line with nothing left, or left out, keeps its words" );
		}
		same( array(), $clean( $at::$asked[0]['words'] ), "{$road}: no detail is sent for it" );
	}
	$many = array_merge( $leads, $leads, $leads );
	$at::$answer = "1. One\n2. Two";
	$n    = $rows();
	$r = $gen->ai_refine_descriptions( $many );
	same( array( 12, 'One', 'Two', 'One', 2 ), array( count( $r ), $r[0]['purchase_summary'], $r[1]['purchase_summary'], $r[10]['purchase_summary'], $rows() - $n ), "{$road}: ten at a time, each a question and a row in the ledger" );
	// a lead that has nothing to ask about has no number, and the next one takes its place
	$at::$answer = "1. One\n2. Two";
	$gap = array( array( 'purchase_summary' => 'Address - 14 Oak Street' ) + $leads[0], $leads[0], $leads[2] );
	same( array( 'Address - 14 Oak Street', 'One', 'Two' ), array_column( $gen->ai_refine_descriptions( $gap ), 'purchase_summary' ), "{$road}: numbers without gaps" );

	/* ── the search in a few sentences ── */
	list( $bid ) = leads_search( array(), array_map( static function ( $l ) { unset( $l['id'] ); return $l; }, $leads ) );
	$at::$asked  = array();
	$at::$answer = 'Four leads, two in Springfield. Lamps for [private] lead the list.';
	same( 'Four leads, two in Springfield. Lamps lead the list.', $gen->ai_batch_summary( $bid ), "{$road}: a mark is taken out of the summary" );
	$sent = $at::$asked[0]['words'];
	same( array(), $clean( $sent ), "{$road}: and it was asked without a name" );
	ok( false === strpos( $sent, 'Generated by' ), "{$road}: nor who ran the search" );
	same( array( 2, ! $outside ), array( substr_count( $sent, '- Springfield | Score:' ), false !== strpos( $sent, 'Northtown' ) ), "{$road}: a town stays; an outside service is told only the ones the business works in" );

	/* ── which lines of all invoices are the product ── */
	$at::$asked  = array();
	$at::$answer = "Item 1, Item 3\nKEYWORDS: oak shelf, [private] shelf";
	$f = $gen->ai_expand_product_filter_from_names( array( 'Shelf, oak', 'Lamp for Alex Example, 14 Oak Street', 'Shelf bracket', 'Call Riley at 555-555-0177', 'Address - 14 Oak Street' ), 'shelf' );
	same( array( array( 'shelf, oak', 'shelf bracket' ), array( 'shelf', 'oak shelf' ) ), array( $f['matched_names'], array_values( $f['keywords'] ) ), "{$road}: the matched lines by their number; a mark is no word to look for" );
	$sent = $at::$asked[0]['words'];
	ok( array() === $clean( $sent ) && false === strpos( $sent, '0177' ) && false === strpos( $sent, 'Riley' ) && false === strpos( $sent, 'Item 5' ), "{$road}: a customer named in a line of an invoice is no part of it, and a line that is an address is not asked about", $sent );
	ok( false !== strpos( $sent, "Item 1: Shelf, oak\n" ) && false !== strpos( $sent, "Item 3: Shelf bracket\n" ), "{$road}: a product is a product, though a customer has it for a surname", $sent );

	/* ── a search for a person ── */
	$at::$asked = array();
	$f = $gen->ai_expand_product_filter_from_names( array( 'Shelf, oak' ), 'Alex Example, Mr. Glass' );
	$v = $gen->ai_strict_validate( $leads, 'Alex Example' );
	if ( $outside ) {
		same( array( false, 'names', array( 'alex example', 'mr. glass' ), array( 11, 12, 13, 14 ), false, array() ), array( $f['ai_used'], $f['not_asked'], $f['raw_keywords'], $v['passed'], $v['ai_used'], $at::$asked ), 'a filter that is a name is not sent: the words are looked for here, and nobody is thrown out' );
	}

	same( array(), $other::$asked, "{$road}: the other road is never asked" );
	same( 0, (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM wp_zdz_llm_holds' ), "{$road}: no money is left booked" );
}

/* ── the ways an Ai writes a verdict ── */
foreach ( array(
	"2. REJECT - lamps"                                   => array( array( array( 2 ), 'REJECT', 'lamps' ) ),
	"Lead 2: REJECT lamps"                                => array( array( array( 2 ), 'REJECT', 'lamps' ) ),
	"- 2. Lead 2 - REJECT: lamps"                         => array( array( array( 2 ), 'REJECT', 'lamps' ) ),
	"### Lead 2 (REJECT)"                                 => array( array( array( 2 ), 'REJECT', '' ) ),
	"Leads 2, 4: REJECT lamps"                            => array( array( array( 2, 4 ), 'REJECT', 'lamps' ) ),
	"Leads 2, 4 and 6: rejected, lamps"                   => array( array( array( 2, 4, 6 ), 'REJECT', 'lamps' ) ),
	"Leads 2-4: REJECT"                                   => array( array( array( 2, 3, 4 ), 'REJECT', '' ) ),
	"| 2 | REJECT | lamps |"                              => array( array( array( 2 ), 'REJECT', 'lamps' ) ),
	"Lead 2:\nREJECT - lamps\nLead 3:\nPASS"              => array( array( array( 2 ), 'REJECT', 'lamps' ), array( array( 3 ), 'PASS', '' ) ),
	"Lead 2:\n**Verdict:** REJECT lamps"                  => array( array( array( 2 ), 'REJECT', 'lamps' ) ),
	"Leads 1-6: REJECT, except 3"                         => array(),
	"Leads 1-6: REJECT, not the third one"                => array(),
	"Leads 1-6: REJECT, not 1 shelf"                      => array( array( array( 1, 2, 3, 4, 5, 6 ), 'REJECT', 'not 1 shelf' ) ),
	"Lead 3: REJECT? No, it has a shelf: PASS"            => array(),
	"Lead 3: REJECT, items did not PASS"                  => array( array( array( 3 ), 'REJECT', 'items did not PASS' ) ),
	"PASS (2):\n1\n4\nREJECT (1):\n2"                     => array(),
	"Only leads with a shelf PASS.\nLead 1:\nPASS"        => array( array( array( 1 ), 'PASS', '' ) ),
	"3 PASS leads and 2 REJECT leads"                     => array(),
	"2 leads PASS"                                        => array(),
	"1. PASS - shelf\n1. REJECT - no, lamps"              => array( array( array( 1 ), 'PASS', 'shelf' ), array( array( 1 ), 'REJECT', 'no, lamps' ) ),
) as $answer => $want ) {
	same( $want, ZL_Lead_Generator::verdicts( $answer ), 'verdicts: ' . strtok( $answer, "\n" ) );
}

/* ── an outside service and a site that knows nobody by name yet, or cannot read who they are ── */
leads_ai_gateway_only();
$books = $GLOBALS['wpdb']->get_results( 'SELECT customer_id, customer_name FROM wp_zana_ledger_invoices', ARRAY_A );
$GLOBALS['wpdb']->query( 'DELETE FROM wp_zana_ledger_invoices' );
$again = static function () { delete_transient( 'zdz_private_names_v1' ); ZDZ_Private::for( 'llm' )->forget(); ZDZ_Plain_Words::forget(); };
$again();
Leads_Ai_Gateway::$asked = array();
$f = $gen->ai_expand_product_filter_from_names( array( 'Shelf, oak' ), 'shelf' );
$v = $gen->ai_strict_validate( $leads, 'shelf' );
$r = $gen->ai_refine_descriptions( $leads );
same( array( 'people', array( 'shelf' ), array( 11, 12, 13, 14 ), array_column( $leads, 'purchase_summary' ), array() ), array( $f['not_asked'], $f['raw_keywords'], $v['passed'], array_column( $r, 'purchase_summary' ), Leads_Ai_Gateway::$asked ), 'no customer known by name: nothing is asked, and each step goes on' );
ok( false !== strpos( $gen->ai_batch_summary( $bid ), 'does not know its customers by name' ) && array() === Leads_Ai_Gateway::$asked, 'and the summary says why there is none' );
leads_ai_customers( array_column( $books, 'customer_name', 'customer_id' ) );
$again();
$idx            = new ReflectionProperty( 'ZDZ_Private', 'memo_idx' );
$idx->setAccessible( true );
$idx->setValue( ZDZ_Private::for( 'llm' ), array( 'unread' => true ) + ZDZ_Private::for( 'llm' )->index() );
ZDZ_Plain_Words::forget();
$x = ( new ZDZ_Core_Poe( 'example-key', 'example-gateway-1' ) )->request( array( array( 'role' => 'user', 'content' => 'Which lamp?' ) ), 0.0, array( '_counted' => true ) );
same( array( false, 'zdz_coder', array() ), array( ZDZ_Plain_Words::ready(), is_wp_error( $x ) ? $x->get_error_code() : 'sent', Leads_Ai_Gateway::$asked ), 'a list of customers that could not be read: the gateway is told nothing at all' );
$again();

/* ── a draft of an e-mail holds a name ── */
if ( class_exists( 'ZL_Email_Words' ) ) {
	leads_ai_router();
	same( false, ZL_Email_Words::told_outside(), 'the site\'s own Ai may write a draft' );
	update_option( 'zdz_llm_role_overrides', array( 'write' => array( 'provider' => 'poe', 'poe_model' => 'example-gateway-1' ) ) );
	same( true, ZL_Email_Words::told_outside(), 'a service that passes questions on may not' );
	Leads_Ai_Router::$asked = array();
	$d = ZL_Email_Words::write( array( 'voice' => 'Plain.', 'rules' => array(), 'examples' => array(), 'first_name' => 'Sam', 'voice_state' => '', 'learning' => false ), array(), array() );
	ok( isset( $d['error'] ) && false !== strpos( $d['error'], 'passes it on' ) && array() === Leads_Ai_Router::$asked, 'the draft is refused before anything is asked, and says why', $d );
	delete_option( 'zdz_llm_role_overrides' );
}

/* ── the money ── */
same( array( 'poe', 'fake' ), $GLOBALS['wpdb']->get_col( "SELECT DISTINCT provider FROM wp_zdz_llm_ledger WHERE caller = 'leads' ORDER BY provider DESC" ), 'both roads are in the ledger' );
foreach ( array( 'router' => null, 'gateway' => static function () { return 'gateway'; } ) as $road => $first ) {
	leads_ai_router( 0.001 );   // spent long ago
	if ( $first ) {
		add_filter( 'zdz_ai_road', $first );
	}
	Leads_Ai_Router::$asked = Leads_Ai_Gateway::$asked = array();
	Leads_Ai_Router::$answer = 'never';
	foreach ( array( 'zdz_model_slot_planner' => 'example-gateway-1' ) as $o => $v ) {
		update_option( $o, $v );
	}
	$f = $gen->ai_expand_product_filter_from_names( array( 'Shelf, oak' ), 'shelf' );
	ok( false === $f['ai_used'] && array( 'shelf' ) === $f['raw_keywords'] && false !== strpos( $f['error'], 'budget for this month is used up' ), "{$road}: a used-up budget is said, and the search goes on with the person's own words", $f );
	$r = $gen->ai_strict_validate( $leads, 'shelf' );
	same( array( array( 11, 12, 13, 14 ), false ), array( $r['passed'], $r['ai_used'] ), "{$road}: nobody is dropped for it" );
	same( array(), Leads_Ai_Router::$asked, "{$road}: nothing was sent" );
	same( false, Zdz_Service_Breaker::is_open( 'leads_ai' ), "{$road}: and the service is not blamed" );
	remove_all_filters( 'zdz_ai_road' );
}

/* ── nothing set up, or no coder ── */
leads_ai_gateway_only();
delete_option( 'zdz_model_slot_planner' );
same( false, ZL_Poe_Client::ready(), 'no model anywhere: Leads has no Ai' );
$p->setValue( $gen, null );
same( array( false, 'No Ai summary: the site\'s Ai is not set up (Zorderz → Ai usage).' ), array( $gen->has_ai(), $gen->ai_batch_summary( $bid ) ), 'and says so' );
leads_ai_router();
$p->setValue( $gen, new ZL_Poe_Client() );
ZDZ_LLM_Road::$coder    = new stdClass();
Leads_Ai_Router::$asked = array();
$r                      = $gen->ai_strict_validate( $leads, 'shelf' );
ok( false === $r['ai_used'] && array() === Leads_Ai_Router::$asked && false !== strpos( $r['error'], 'nothing was sent' ), 'with no coder nothing is sent', $r );

leads_harness_done( 'what the Ai is shown of a customer' );
