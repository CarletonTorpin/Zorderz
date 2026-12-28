<?php
/**
 * A change to an estimate changes what was asked, and nothing else: what a line carries stays on that line, here and in the
 * billing system, and what is said of the change is what became of it.
 *
 *   1. a line that gets another name keeps the tax it has there; only a new one gets the business's
 *   2. this app's copy has each tax on its own line, also with lines of the house or the office between them
 *   3. the team's note, size, and side stay on every line, in words and by hand
 *   4. the deposit wording is corrected on its own line
 *   5. half a piece is counted in the measurements for the CRM
 *   6. a change whose answer was lost: looked for at once, never made twice, and said as it is
 *   7. one at a time per document, in words as by hand
 *   8. an older estimate is approved at the price on the screen
 *   9. one that never got the lines the business puts on its papers gets them before it is approved, and the person looks
 *      again; whoever takes one off has it off for good
 *  10. a plain "no" of the billing system is told as one, and not remembered as a lost answer
 *  11. a line with another name keeps the team's size and note also where the two copies have not the same lines
 *  12. a lost answer beside somebody else's change, and whoever opens the estimate
 *  13. "Edit lines" takes an eighth and a third, and works where the database has no named locks
 *
 * Standalone (its own PHP process). Nothing leaves it. Run: php tests/unit/test-estimate-changes-kept.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/estimate-change-bed.php';
$said = static function ( array $r ): string { return (string) ( $r['message'] ?? ( $r['error'] ?? '' ) ); };

/* 1. another name, the same tax */

$vat = array( array( 'VAT', 20, true ), array( 'VAT', 5, false ) );
business( $vat );
$paper = array( there( 'Sign', 'red', 1, 100, '20' ), there( 'Catalog', 'printed', 1, 200, '5' ), there( 'Fitting abroad', '', 1, 300 ) );
foreach ( array( 0 => 'Sign, large', 1 => 'Catalog, bound', 2 => 'Fitting in Oslo' ) as $i => $name ) {
	$r             = office( make(), $paper );
	$c             = in_words( $r, static function ( $l ) use ( $i, $name ) { $l[ $i ]['description'] = $name; return $l; } );
	$want          = lines_there( office( $r, array_replace( $paper, array( $i => array( 'name' => $name ) + $paper[ $i ] ) ) ) );
	$r             = office( make(), $paper );
	$c             = in_words( $r, static function ( $l ) use ( $i, $name ) { $l[ $i ]['description'] = $name; return $l; } );
	is_same( array( true, $want, array( 630.0, 630.0 ) ), array( $c['ok'], lines_there( $r ), totals( $r ) ), "{$paper[ $i ]['name']} becomes {$name}: the same tax, the same total" );
	is_same( 0 !== $i, false !== strpos( $said( $c ), 'check the tax on that line' ), 'said where its tax is not the one the business would put on it: ' . $said( $c ) );
}
$r = office( make(), $paper );
$c = in_words( $r, static function ( $l ) { $l[1]['description'] = 'Catalog, bound'; $l[] = li( 'Hook', '', 1, 10 ); return $l; } );
is_same( array( 'Catalog, bound, printed: 1 x 200.00 VAT 5', 'Hook: 1 x 10.00 VAT 20' ), array( lines_there( $r )[1], lines_there( $r )[3] ), 'a new line beside it gets the usual one' );
$r = office( make(), array( there( 'Sign', 'to be measured', 1, 0 ), there( 'Fitting', '', 1, 100, '20' ) ) );
$c = in_words( $r, static function ( $l ) { $l[0]['unit_price'] = 50; return $l; } );
is_same( 'Sign, to be measured: 1 x 50.00 VAT 20', lines_there( $r )[0], 'and so does a line that gets its first price' );
$r = office( make(), array( there( 'Sign', 'red', 1, 100 ), there( 'Fitting abroad', '', 1, 300 ) ) );
$c = in_words( $r, static function ( $l ) { $l[1]['description'] = 'Fitting in Oslo'; return $l; } );
is_same( array( 'Fitting in Oslo: 1 x 300.00', array( 400.0, 400.0 ) ), array( lines_there( $r )[1], totals( $r ) ), 'on one that has no tax at all none is put on' );
has( 'It has no tax in the billing system', $said( $c ), 'and that is said' );

/* 2. each tax on its own line here */

business( array( array( 'VAT', 20, true ) ), array( 'estimate' => array( 'trailing' => array( array( 'text' => 'Thank you.' ) ) ) ) );
$r = make();
office( $r, array_merge( ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'], array( there( 'Extra trip', '', 1, 100, '20' ) ) ) );   // typed under the closing line
$c = in_words( $r, static function ( $l ) { $l[1]['quantity'] = 2; return $l; } );
is_same( array( true, array( 1296.0, 1296.0 ) ), array( $c['ok'], totals( $r ) ), 'a line under the closing one: the same total here and there' );
is_same( array( array( array( 'VAT', 20 ) ), array(), array( array( 'VAT', 20 ) ) ), array( items( $r )[1]['tax'], items( $r )[2]['tax'], items( $r )[3]['tax'] ), 'the tax is on the trip, not on the thanks' );
business( array( array( 'VAT', 20, true ) ), array( 'estimate' => array( 'leading' => array( array( 'description' => 'Valid 30 days' ) ) ) ) );
$r = office( make(), array( there( 'Widget', 'white', 3, 300, '20' ), there( 'Fitting', '', 1.5, 40, '5' ) ) );   // the office took the opening line off and changed a tax
$c = in_words( $r, static function ( $l ) { $l[1]['quantity'] = 2; return $l; } );
is_same( array( true, array( 1164.0, 1164.0 ) ), array( $c['ok'], totals( $r ) ), 'a line of the house comes on again: the tax the office chose stays, here too' );
business();

/* 3. the team's part of a line */

$team = static function ( array $r ): array { return array_map( static function ( $l ) { return trim( $l['description'] . '|' . ( $l['dimensions'] ?? '' ) . '|' . ( $l['side']['text'] ?? '' ) . '|' . ( $l['notes'] ?? '' ), '|' ); }, items( $r ) ); };
$two  = array( li( 'Widget', 'white', 3, 300, array( 'notes' => 'use the long screws', 'dimensions' => '24 x 36', 'side' => array( 'text' => 'north' ) ) ), li( 'Fitting', '', 1.5, 40, array( 'notes' => 'behind the door' ) ) );
$whole = array( 'Widget|24 x 36|north|use the long screws', 'Fitting|||behind the door' );
$hook = array( 'type' => 'add', 'name' => 'Hook', 'qty' => '1', 'rate' => '3' );
foreach ( array( 'keep', 'team_only' ) as $sizes ) {
	update_option( ZEST_Sizes::OPT, $sizes );
	$r = make( $two );
	in_words( $r, static function ( $l ) { $l[1]['quantity'] = 2; return $l; } );
	is_same( $whole, $team( $r ), "a quantity in words: every note stays ({$sizes})" );
	by_hand( $r, array( array( 'type' => 'qty', 'line' => 0, 'to' => '4' ), $hook ) );
	is_same( array_merge( $whole, array( 'Hook' ) ), $team( $r ), "a line put on by hand: they stay, and the new one has none ({$sizes})" );
	by_hand( $r, array( array( 'type' => 'remove', 'line' => 0 ) ) );
	is_same( array( $whole[1], 'Hook' ), $team( $r ), "a line taken off by hand ({$sizes})" );
}
ZDZ_Test_FB::$on = false;   // no billing system: the reader is shown the notes, so one it leaves out was taken off
$r = make( $two );
in_words( $r, static function ( $l ) { unset( $l[1]['notes'] ); return $l; } );
is_same( array( $whole[0], 'Fitting' ), $team( $r ), 'a note taken off in words is gone' );
by_hand_here( $r, array( $hook, array( 'type' => 'remove', 'line' => 1 ) ) );
is_same( array( $whole[0], 'Hook' ), $team( $r ), 'by hand, in this app alone' );
ZDZ_Test_FB::$on = true;
update_option( ZEST_Sizes::NOTES_OPT, 'paper' );   // notes are printed: they are in the words of the line there
$r = make( $two );
by_hand( $r, array( array( 'type' => 'text', 'line' => 1, 'field' => 'description', 'to' => '' ) ) );
is_same( array( $whole[0], 'Fitting' ), $team( $r ), 'a printed note that was taken out of the words does not come back' );
update_option( ZEST_Sizes::NOTES_OPT, 'team' );

$frame  = static function ( string $size, float $price = 80 ): array { return li( 'Frame', 'white', 1, $price, array( 'dimensions' => $size ) ); };
$frames = array( $frame( '20 x 32' ), $frame( '21 x 32' ), $frame( '22 x 32', 95 ) );
$sized  = static function ( array $r ): array { return array_map( static function ( $l ) { return $l['dimensions'] ?? ''; }, items( $r ) ); };
$cases  = array(
	'the last taken off'         => array( array( array( 'type' => 'remove', 'line' => 2 ) ), array( '20 x 32', '21 x 32' ) ),
	'the first taken off'        => array( array( array( 'type' => 'remove', 'line' => 0 ) ), array( '21 x 32', '22 x 32' ) ),
	'the one between taken off'  => array( array( array( 'type' => 'remove', 'line' => 1 ) ), array( '20 x 32', '22 x 32' ) ),
	'one put on'                 => array( array( $hook ), array( '20 x 32', '21 x 32', '22 x 32', '' ) ),
	'one off, another put on'    => array( array( array( 'type' => 'remove', 'line' => 0 ), array( 'type' => 'add', 'name' => 'Frame', 'description' => 'white', 'qty' => '1', 'rate' => '80' ) ), array( '21 x 32', '22 x 32', '' ) ),
	'two prices, one name'       => array( array( array( 'type' => 'rate', 'line' => 0, 'to' => '95' ), array( 'type' => 'text', 'line' => 2, 'field' => 'name', 'to' => 'Frame, large' ) ), array( '20 x 32', '21 x 32', '22 x 32' ) ),
);
foreach ( $cases as $what => $case ) {
	foreach ( array( true, false ) as $on ) {
		ZDZ_Test_FB::$on = $on;
		$r               = make( $frames );
		$on ? by_hand( $r, $case[0] ) : by_hand_here( $r, $case[0] );
		is_same( $case[1], $sized( $r ), 'three of one name, ' . $what . ( $on ? '' : ', without a billing system' ) );
	}
}
ZDZ_Test_FB::$on = true;
business( array(), array( 'estimate' => array( 'leading' => array( array( 'description' => 'Valid 30 days' ) ) ) ) );
$r = make( $frames );
by_hand( $r, array( array( 'type' => 'remove', 'line' => 1 ), $hook ) );
is_same( array( '', '21 x 32', '22 x 32', '' ), $sized( $r ), 'with a line of the house above them there' );
business();
$r = make( $frames );
in_words( $r, static function ( $l ) { array_pop( $l ); return $l; } );
is_same( array( '20 x 32', '21 x 32' ), $sized( $r ), 'in words' );
update_option( ZEST_Sizes::OPT, 'keep' );

/* 4. the deposit wording */

business( array(), array( 'estimate' => array( 'leading' => array( array( 'description' => 'Valid 30 days' ) ) ) ) );
$GLOBALS['zdz_test_options']['zest_deposit_house_limit'] = array( 'percent' => 10, 'fixed_cents' => 100000 );
ZEST_Deposit_Limit::reset();
$r = make( array(), array( 'notes' => "50% deposit due at signing.\nThank you." ) );
$x = there( 'Payment', '50% deposit due at signing.', 1, 0 );   // a line of words alone, there and here
office( $r, array_merge( ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'], array( $x ) ) );
$GLOBALS['wpdb']->update( 'wp_zest_estimates', array( 'items_json' => json_encode( array_merge( items( $r ), array( li( 'Payment', $x['description'], 1, 0 ) ) ) ) ), array( 'id' => $r['row_id'] ) );
$row = row( $r );
$own = static function ( string $what, ...$args ) { $m = new ReflectionMethod( 'ZEST_Deposit_Check', $what ); $m->setAccessible( true ); return $m->invoke( null, ...$args ); };
$was = items( $r );
list( list( $notes, $terms, $new, $removed ), , $had ) = $own( 'fix_of', $row, ZEST_Deposit_Check::doc_for( $row )[0] );
$own( 'store_local', $row, $notes, $terms, $new, $had );
$now = items( $r );
is_same( true, count( $removed ) > 0 && false === strpos( row( $r )['notes'], '50%' ), 'there is something to correct' );
is_same( array( $was[0], $was[1] ), array( $now[0], $now[1] ), 'with a line of the house above them there, the priced lines stay as they are' );
is_same( array( 'Payment', false ), array( $now[3]['description'], strpos( $now[3]['sub_description'], '50%' ) ), 'and the wording is corrected where it stands' );
business();

/* 5. half a piece in the measurements */

is_same(
	array( "1. Vinyl banner [100 x 200] \u{00D7} 2.5", "2. Half sheet of plywood \u{00D7} 0.5", "3. Hook \u{00D7} 2" ),
	ZEST_Added_Measurements::note_item_lines( array( li( 'Vinyl banner', '', 2.5, 40, array( 'dimensions' => '100 x 200' ) ), li( 'Half sheet of plywood', '', 0.5, 60 ), li( 'Nothing of it', '', 0, 5 ), li( 'Hook', '', '2.0', 1 ) ) ),
	'halves are counted, and only what is counted as none is left out'
);

/* 6. a lost answer */

$five  = static function ( $l ) { $l[0]['quantity'] = 5; return $l; };
$hooks = static function ( $l ) { $l[] = li( 'Hook', '', 1, 10 ); return $l; };
$count = static function ( array $r ): int { return count( preg_grep( '/^Hook/', lines_there( $r ) ) ); };
/** The next change arrives there, its answer is lost, and it cannot be looked at either. */
$silent = static function (): void {
	ZDZ_Test_FB::$says = array( 'PUT /estimates' => 'lost' );
	ZDZ_Test_FB::$then = array( 'PUT /estimates', static function () { ZDZ_Test_FB::$says += array( 'GET /estimates' => 'down' ); } );
};
$again = static function (): void { ZDZ_Test_FB::$says = array(); };

$r                 = make();
$card              = card( $r, $five );
ZDZ_Test_FB::$says = array( 'PUT /estimates' => 'lost' );
$one               = confirm( $r, $card );
$again();
is_same( array( true, array( 1560.0, 1560.0 ) ), array( $one['ok'], totals( $r ) ), 'its answer is lost: it is looked for, and it is there: ' . $said( $one ) );

$r    = make();
$card = card( $r, $hooks );
$silent();
$one = confirm( $r, $card );
$again();
is_same( array( false, array( 970.0, 960.0 ) ), array( $one['ok'], totals( $r ) ), 'there, and nobody can see it: not called made' );
has( 'may be there all the same', $said( $one ), 'the person is told' );
has( 'Try again in a minute', $said( $one ), 'and not sent to do it again', false );
$two = confirm( $r, $card );
is_same( array( true, 1, array( 970.0, 970.0 ) ), array( $two['ok'], $count( $r ), totals( $r ) ), 'pressed again: it is there once, and here too: ' . $said( $two ) );
is_same( 2, (int) count( array_filter( card( $r, $hooks )['preview']['line_items'], static function ( $l ) { return 'Hook' === $l['description']; } ) ), 'a second one is a new wish now, with its own card' );

$r    = make();
$card = card( $r, $hooks );
$silent();
confirm( $r, $card );
$again();
$wish = card( $r, $hooks, 'one more time: a hook for 10' );
is_same( array( false, 1, array( 970.0, 970.0 ) ), array( $wish['ok'], $count( $r ), totals( $r ) ), 'asked for again in words: no card, and this app has it now' );
has( 'is there after all', $said( $wish ), 'the person is told' );
is_same( true, card( $r, $hooks )['ok'], 'asked once more it is a wish of its own' );

$r    = make();
$card = card( $r, $hooks );
$silent();
confirm( $r, $card );
$again();
ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'][0]['qty'] = '4';   // and the office changed another line since
$wish = card( $r, $hooks );
is_same( false, $wish['ok'], 'it is there with somebody else\'s change' );
has( 'is there after all', $said( $wish ), 'said as it is' );
is_same( true, card( $r, $hooks )['ok'], 'once' );

$r                 = make();
$card              = card( $r, $hooks );
ZDZ_Test_FB::$says = array( 'PUT /estimates' => 'down' );
$one               = confirm( $r, $card );
$again();
has( 'is not there so far', $said( $one ), 'it never arrived, and the document says so' );
is_same( array( true, 1 ), array( confirm( $r, $card )['ok'], $count( $r ) ), 'pressed again it is made, once' );

$r                 = make();
$card              = card( $r, $hooks );
ZDZ_Test_FB::$says = array( 'PUT /estimates' => array( 422, '{"response":{"errors":[{"errno":1002,"field":"lines","message":"no"}]}}' ) );
$one               = confirm( $r, $card );
$again();
has( 'refused this change', $said( $one ), 'a plain refusal is one' );
is_same( array(), get_option( ZEST_Lost_Answer::OPT, array() ), 'and nothing is left to look for' );

$ch    = array( array( 'type' => 'qty', 'line' => 0, 'to' => '5' ), array( 'type' => 'add', 'name' => 'Hook', 'qty' => '1', 'rate' => '10' ) );
$r     = make();
$doc   = ZDZ_Test_FB::$ests[ (int) $r['id'] ];
$base  = ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), (string) $doc['notes'] );
$batch = str_repeat( 'd', 40 );
$silent();
$one = by_hand( $r, $ch, $batch, $base );
$again();
is_same( false, $one[0], 'by hand' );
has( 'may be there all the same', (string) $one[1]['message'], 'said the same way' );
$two = by_hand( $r, $ch, $batch, $base );
is_same( array( true, 1, array( 1570.0, 1570.0 ), 2 ), array( $two[0], $count( $r ), totals( $r ), count( $two[1]['summary'] ?? array() ) ), 'saved again: made once, here too, with its history: ' . json_encode( $two[1]['message'] ?? $two[1]['verify_note'] ) );

$r = make();
$silent();
by_hand( $r, array( $hook ) );
$again();
$two = by_hand( $r, array( $hook ) );   // the same wish, worked out anew on what stands there now
is_same( array( false, 1 ), array( $two[0], $count( $r ) ), 'a new save of the same is stopped once: ' . ( $two[1]['message'] ?? '' ) );

$r     = make();
$doc   = ZDZ_Test_FB::$ests[ (int) $r['id'] ];
$base  = ZEST_Line_Edits::base_hash( ZEST_Line_Edits::lines_from_doc( $doc ), (string) $doc['notes'] );
$batch = str_repeat( 'f', 40 );
foreach ( array( 'down', array( 422, '{"response":{"errors":[{"errno":1002,"field":"lines","message":"no"}]}}' ) ) as $how ) {
	ZDZ_Test_FB::$says = array( 'PUT /estimates' => $how );
	by_hand( $r, $ch, $batch, $base );
}
$again();
is_same( array( true, 1, 2 ), array( by_hand( $r, $ch, $batch, $base )[0], $count( $r ), count( ZEST_Billing_View::history( 'estimate', $r['id'] ) ) ), 'the third press is the one that is saved, and the history has each change once' );

$sent = ZDZ_Test_FB::$ests[ (int) $r['id'] ];
is_same( true, ZEST_Lost_Answer::is_there( array( 'notes' => " Thank you. \r\n", 'lines' => $sent['lines'] ), array( 'notes' => 'Thank  you.', 'lines' => array_map( static function ( $l ) { return array( 'qty' => number_format( (float) $l['qty'], 2 ), 'name' => htmlspecialchars( $l['name'] ) ) + $l; }, $sent['lines'] ) ) + $sent ), 'how a number or a space is written there makes no difference' );
is_same( false, ZEST_Lost_Answer::is_there( array( 'lines' => $sent['lines'] ), array( 'lines' => array_map( static function ( $l ) { return array( 'taxName1' => 'VAT', 'taxAmount1' => '20' ) + $l; }, $sent['lines'] ) ) ), 'a tax does' );
is_same( false, strpos( (string) json_encode( get_option( ZEST_Lost_Answer::OPT, array() ) ), 'Hook' ), 'no word of a document is kept' );

/* 7. one at a time */

$r    = make();
$name = 'zest_bv_estimate_' . $r['id'];
$card = card( $r, static function ( $l ) { $l[1]['quantity'] = 2; return $l; } );
$b    = null;
$held = null;
$log  = count( ZDZ_Test_FB::$log );
ZDZ_Test_FB::$then = array( 'GET /estimates', static function () use ( $r, &$b, &$held, $name, $site ) {   // the reading before the last
	ZDZ_Test_FB::$then = array( 'GET /estimates', static function () use ( $r, &$b, &$held, $name, $site ) {
		$held = in_array( $name, $site->db()->held, true );
		$b    = by_hand( $r, array( array( 'type' => 'rate', 'line' => 0, 'to' => '250' ) ), '', '', CASEY );
	} );
} );
$a = confirm( $r, $card );
is_same( array( 'GET', 'GET', 'PUT' ), array_column( array_slice( ZDZ_Test_FB::$log, $log ), 0 ), 'one confirm reads twice and writes' );
is_same( array( true, true, false ), array( $a['ok'], $held, $b[0] ), 'a save by hand between its reading and its writing waits its turn' );
has( 'Someone is saving this document right now', (string) $b[1]['message'], 'and is told so' );
is_same( array( array(), array( 'Widget, white: 3 x 300.00', 'Fitting: 2 x 40.00' ) ), array( $site->db()->held, lines_there( $r ) ), 'the first is written, and the lock is given back' );
$card               = card( $r, $five );
$site->db()->busy[] = $name;
$a                  = confirm( $r, $card );
$site->db()->busy   = array();
is_same( array( false, 'Widget, white: 3 x 300.00' ), array( $a['ok'], lines_there( $r )[0] ), 'while somebody else saves it, nothing is written: ' . $said( $a ) );

/* 8. an older estimate of a business that rounds its prices */

$old = array( li( 'Widget', 'white', 2, 101.2, array( 'confidence' => 95 ) ), li( 'Money off', '', 1, -20, array( 'is_discount' => true ) ) );
business( array(), array( 'rounding' => array( 'price' => array( 'increment' => 5, 'mode' => 'ceil' ) ) ) );
foreach ( array( true, false ) as $marked ) {
	ZDZ_Test_FB::$on = false;
	$r               = make();
	ZDZ_Test_FB::$on = true;
	$GLOBALS['wpdb']->update( 'wp_zest_estimates', array( 'items_json' => json_encode( $old ) ), array( 'id' => $r['row_id'] ) );   // as an older version left it
	$see = ZEST_Doc_Renderer::row_total( row( $r ) );
	$a   = $marked ? ZEST_Approve::approve( row( $r ), ALEX, array( 'language_ok' => 'yes' ) ) : ZEST_Dashboard::to_billing( row( $r ), ALEX );
	is_same( array( 182.4, array( 182.4, 182.4 ) ), array( $see, totals( $r ) ), 'what the screen says is what is made: ' . $a['message'] );
}
business();

/* 9. the lines the business puts on every estimate */

$house = array( 'estimate' => array( 'trailing' => array( array( 'text' => 'Delivery', 'price' => 45, 'only_if' => 'has_priced_line' ), array( 'text' => 'Prices hold for 30 days.' ) ) ) );
$names = static function ( array $r ): array { return array_column( items( $r ), 'description' ); };
/** One that an older version made while nothing but this app was there: it has none of the business's own lines, and does not say that it has. */
$alone = static function ( array $lines = array(), array $over = array() ): array {
	ZDZ_Test_FB::$on = false;
	$r               = make( $lines, $over );
	ZDZ_Test_FB::$on = true;
	$own             = array_values( array_filter( items( $r ), static function ( $l ) use ( $lines ) { return empty( $l['is_metadata'] ) || in_array( $l['description'], array_column( $lines, 'description' ), true ); } ) );
	$GLOBALS['wpdb']->update( 'wp_zest_estimates', array( 'items_json' => json_encode( $own ), 'item_count' => count( $own ), 'house_lines' => 0, 'tax_amount' => ZEST_Tax::rows( $own )['added'] / 100 ), array( 'id' => (int) $r['row_id'] ) );
	return $r;
};
$yes   = static function ( array $r, int $uid = ALEX ): array { $GLOBALS['zdz_test_current_user'] = $uid; $a = ZEST_Approve::approve( row( $r ), $uid, array( 'language_ok' => 'yes' ) ); $GLOBALS['zdz_test_current_user'] = ALEX; return $a; };
$made  = static function (): int { return count( ZDZ_Test_FB::asked( 'POST /estimates' ) ); };
$off   = static function ( array $r, string $name ): void { by_hand_here( $r, array( array( 'type' => 'remove', 'line' => array_search( $name, array_column( items( $r ), 'description' ), true ) ) ) ); };
foreach ( array( 'plain' => array(), 'rounding' => array( 'rounding' => array( 'price' => array( 'increment' => 5, 'mode' => 'ceil' ) ) ) ) as $how => $round ) {
	business( array(), $house + $round );
	$r = $alone();
	$n = $made();
	$a = $yes( $r );
	is_same( array( false, 'moved', $n, '' ), array( $a['ok'], $a['code'], $made(), row( $r )['billing_doc_id'] ), "its lines were not on it: not approved yet, and nothing went out ({$how})" );
	is_same( array( array( 'Widget', 'Fitting', 'Delivery', 'Prices hold for 30 days.' ), 1005.0 ), array( $names( $r ), ZEST_Doc_Renderer::row_total( row( $r ) ) ), "they are on it now, where the person sees them ({$how})" );
	foreach ( array( 'Delivery', '$45.00', 'Prices hold for 30 days.', '$1,005.00' ) as $word ) {
		has( $word, $a['message'], 'and they are named' );
	}
	$a = $yes( $r );
	is_same( array( true, $n + 1, array( 1005.0, 1005.0 ) ), array( $a['ok'], $made(), totals( $r ) ), "approved after a second look: there is what was on the screen ({$how}): " . $a['message'] );
}
$r = $alone();
$yes( $r );
$off( $r, 'Delivery' );
$a = $yes( $r );
is_same( array( true, array( 960.0, 960.0 ), array( 'Widget', 'Fitting', 'Prices hold for 30 days.' ) ), array( $a['ok'], totals( $r ), $names( $r ) ), 'whoever takes one off has it off: ' . $a['message'] );
is_same( true, ZEST_Approve::send( row( $r ), ALEX )['ok'], 'and it is sent as it was approved' );

$r = $alone();
$c = in_words( $r, static function ( $l ) { $l[1]['quantity'] = 2; return $l; } );
$x = ZEST_Doc_Renderer::row_total( row( $r ) );
$a = $yes( $r );
is_same( array( true, 980.0, false, 1025.0 ), array( $c['ok'], $x, $a['ok'], ZEST_Doc_Renderer::row_total( row( $r ) ) ), 'changed in words first: the priced one is still named before it is approved' );
$a = $yes( $r );
is_same( array( true, array( 1025.0, 1025.0 ), 1 ), array( $a['ok'], totals( $r ), count( array_keys( $names( $r ), 'Prices hold for 30 days.', true ) ) ), 'then it goes, with each line once' );

$r = $alone();
$GLOBALS['wpdb']->update( 'wp_zest_estimates', array( 'items_json' => json_encode( array( li( 'Widget', '', 1, 0 ) ) ) ), array( 'id' => (int) $r['row_id'] ) );   // made without a price
$c = in_words( $r, static function ( $l ) { $l[0]['unit_price'] = 300; return $l; } );
is_same( array( true, 345.0 ), array( $c['ok'], ZEST_Doc_Renderer::row_total( row( $r ) ) ), 'its first price in words: the lines come on, on the card' );
$c = in_words( $r, static function ( $l ) { return array_values( array_filter( $l, static function ( $x ) { return 'Delivery' !== $x['description']; } ) ); } );
$a = $yes( $r );
is_same( array( true, true, array( 300.0, 300.0 ) ), array( $c['ok'], $a['ok'], totals( $r ) ), 'taken off in words: approved in one press, and off' );

$r = $alone( array( li( 'Widget', 'white', 3, 300 ), li( 'Delivery', 'by the river', 1, 60 ), li( 'Prices hold for 30 days.', '', 1, 0 ) ) );
$a = $yes( $r );
is_same( array( true, array( 960.0, 960.0 ), 'by the river' ), array( $a['ok'], totals( $r ), items( $r )[1]['sub_description'] ), 'one that has them, at somebody\'s own price: approved at once, as it stands' );

foreach ( array( 'sent' => array( 'sent_at' => '2026-12-01 10:00:00', 'status' => 'sent' ), 'accepted' => array( 'status' => 'accepted', 'accepted_at' => '2026-12-01 10:00:00' ) ) as $how => $set ) {
	$r = $alone();
	$GLOBALS['wpdb']->update( 'wp_zest_estimates', $set, array( 'id' => (int) $r['row_id'] ) );
	$a = $yes( $r );
	is_same( array( true, array( 960.0, 960.0 ) ), array( $a['ok'], totals( $r ) ), "its customer has seen it ({$how}): it goes there as they saw it" );
	has( 'Delivery', $a['message'], 'and what it goes without is said' );
}

$r = $alone();
update_user_meta( ALEX, ZEST_Rights::META, array( 'view_pricing' => 'no', 'edit_pricing' => 'no' ) );
$a = $yes( $r );
delete_user_meta( ALEX, ZEST_Rights::META );
is_same( array( false, true, 0 ), array( $a['ok'], false !== strpos( $a['message'], 'Delivery' ), preg_match( '/\d{2,}[.,]\d\d/', $a['message'] ) ), 'somebody who sees no prices reads none: ' . $a['message'] );

$r = make();
$c = in_words( $r, static function ( $l ) { return array_values( array_filter( $l, static function ( $x ) { return 'Delivery' !== $x['description']; } ) ); } );
is_same( array( true, array( 960.0, 960.0 ) ), array( $c['ok'], totals( $r ) ), 'one made with a billing system has them from the start, and one that is taken off is off' );
business( array( array( 'VAT', 20, true ) ), $house );
$r = $alone();
$x = ZEST_Doc_Renderer::row_total( row( $r ) );
business( array( array( 'VAT', 10, true ) ), $house );   // the list changed since
$a = $yes( $r );
is_same( array( 1152.0, array( array( 'VAT', 20 ) ), array( array( 'VAT', 10 ) ), 1201.5 ), array( $x, items( $r )[0]['tax'], items( $r )[2]['tax'], ZEST_Doc_Renderer::row_total( row( $r ) ) ), 'the lines that stood keep their tax, and the new one has today\'s' );
business();
$r = $alone();
is_same( array( true, array( 960.0, 960.0 ) ), array( $yes( $r )['ok'], totals( $r ) ), 'a business without such lines notices nothing of it' );

/* 10. a plain "no" */

$no = array(
	'may read and not write' => array( 403, '{"error":"insufficient_scope","error_description":"no"}', 'with access to estimates' ),
	'not allowed, in a list' => array( 403, '{"response":{"errors":[{"errno":1003,"field":"","message":"no"}]}}', 'with access to estimates' ),
	'not understood'         => array( 400, '{"message":"no"}', 'refused this change' ),
	'locked'                 => array( 409, '{"message":"no"}', 'refused this change' ),
	'not valid'              => array( 422, '{"response":{"errors":[{"errno":1002,"field":"lines","message":"no"}]}}', 'refused this change' ),
	'no such page'           => array( 404, '<html>no</html>', 'refused this change' ),
	'too many requests'      => array( 429, '{"message":"no"}', 'is not there so far' ),
	'too slow'               => array( 408, '{"message":"no"}', 'is not there so far' ),
	'its server failed'      => array( 500, '{"response":{"errors":[{"errno":1,"message":"no"}]}}', 'is not there so far' ),
	'busy'                   => array( 503, 'busy', 'is not there so far' ),
);
foreach ( $no as $what => list( $code, $body, $words ) ) {
	delete_option( ZEST_Lost_Answer::OPT );
	$r                 = make();
	$card              = card( $r, $five );
	ZDZ_Test_FB::$says = array( 'PUT /estimates' => array( $code, $body ) );
	$n                 = count( ZDZ_Test_FB::$log );
	$one               = confirm( $r, $card );
	$asked             = array_column( array_slice( ZDZ_Test_FB::$log, $n ), 0 );
	$again();
	$plain = 'is not there so far' !== $words;
	has( $words, $said( $one ), "{$what} ({$code})" );
	is_same( array( $plain ? 0 : 1, $plain ? 'PUT' : 'GET' ), array( count( (array) get_option( ZEST_Lost_Answer::OPT, array() ) ), end( $asked ) ), "{$what} ({$code}): " . ( $plain ? 'nothing to look for' : 'looked for' ) );
	is_same( array( true, array( 1560.0, 1560.0 ) ), array( confirm( $r, card( $r, $five ) )['ok'], totals( $r ) ), "{$what} ({$code}): it goes on afterwards" );
}
delete_option( ZEST_Lost_Answer::OPT );

/* 11. another name, on an estimate from before this app's copy had every line */

update_option( ZEST_Sizes::OPT, 'team_only' );
business( array(), array( 'estimate' => array( 'trailing' => array( array( 'text' => 'Thank you.' ) ) ) ) );
$part = static function ( array $r ): array { return array_map( static function ( $l ) { return $l['description'] . '|' . ( $l['dimensions'] ?? '' ) . '|' . ( $l['notes'] ?? '' ); }, items( $r ) ); };
$kit  = array( li( 'Frame', 'white', 1, 80, array( 'dimensions' => '20 x 32', 'notes' => 'long screws' ) ), li( 'Shelf', '', 1, 50, array( 'dimensions' => '10 x 40', 'notes' => 'oak' ) ) );
$bare = static function ( array $l ): array { return array_map( static function ( $x ) { return array_intersect_key( $x, array_flip( array( 'description', 'sub_description', 'quantity', 'unit_price' ) ) ); }, $l ); };
$r    = make( $kit );
$GLOBALS['wpdb']->update( 'wp_zest_estimates', array( 'items_json' => json_encode( array_slice( items( $r ), 0, 2 ) ) ), array( 'id' => (int) $r['row_id'] ) );
$card = card( $r, static function ( $l ) use ( $bare ) { $l = $bare( $l ); $l[0]['description'] = 'Window frame'; return $l; } );
is_same( array( 'Line 1 (Window frame): name reworded' ), array_map( static function ( $x ) { return (string) preg_replace( '/reworded:.*/', 'reworded', $x ); }, $card['said'] ), 'the card says what was asked, and nothing else' );
confirm( $r, $card );
is_same( array( 'Window frame|20 x 32|long screws', 'Shelf|10 x 40|oak', 'Thank you.||' ), $part( $r ), 'its size and note stay' );
$r = make( $kit );
office( $r, array_merge( array( there( 'Site visit', '', 1, 25 ) ), ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'] ) );   // the office put a line on meanwhile
in_words( $r, static function ( $l ) use ( $bare ) { $l = $bare( $l ); $l[2]['description'] = 'Oak shelf'; return $l; } );
is_same( array( 'Site visit||', 'Frame|20 x 32|long screws', 'Oak shelf|10 x 40|oak', 'Thank you.||' ), $part( $r ), 'also where the office put a line on' );
update_option( ZEST_Sizes::OPT, 'keep' );
business();

/* 12. a lost answer beside somebody else's change */

$r = make();
$silent();
$one = by_hand( $r, array( array( 'type' => 'qty', 'line' => 0, 'to' => '5' ) ) );
$again();
ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'][1]['unit_cost']['amount'] = '41.00';   // the office changes another line
is_same( false, $one[0], 'its answer is lost' );
$see = ZEST_Lost_Answer::settle( 'estimate', ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] ), ALEX );
has( 'is there after all', $see, 'found all the same, by the line that was changed' );
is_same( array( array( 1561.5, 1561.5 ), 1 ), array( totals( $r ), count( ZEST_Billing_View::history( 'estimate', (string) $r['id'] ) ) ), 'this app\'s copy and the history have it' );
$r    = make();
$card = card( $r, $hooks );
$silent();
confirm( $r, $card );
$again();
ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'][0]['qty'] = '4';
is_same( array( true, 1, array( 1270.0, 1270.0 ) ), array( confirm( $r, $card )['ok'], $count( $r ), totals( $r ) ), 'pressed again beside the office\'s change: there once, and here as it is there' );
$r = make();
$silent();
by_hand( $r, array( array( 'type' => 'qty', 'line' => 0, 'to' => '5' ) ) );
$again();
ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'][0]['qty'] = '6';   // the very same line
$see = ZEST_Lost_Answer::settle( 'estimate', ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] ), ALEX );
has( 'the same lines were changed there since', $see, 'the same line changed again there: nobody can tell, and that is said' );
is_same( array( array( 1860.0, 1860.0 ), 0 ), array( totals( $r ), count( ZEST_Billing_View::history( 'estimate', (string) $r['id'] ) ) ), 'this app\'s copy is as it is there, and the history says nothing it does not know' );

$r    = make();
$card = card( $r, $five );
ZDZ_Test_FB::$says = array( 'PUT /estimates' => 'down' );
confirm( $r, $card );
$again();
ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'][1]['qty'] = '2';
is_same( array( '', 1, true ), array( ZEST_Lost_Answer::settle( 'estimate', ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] ), ALEX, true ), count( get_option( ZEST_Lost_Answer::OPT ) ), card( $r, $five )['ok'] ), 'it never arrived, and the office changed another line: nobody is held up, and it is still looked for' );
delete_option( ZEST_Lost_Answer::OPT );

/* 13. "Edit lines": an eighth, a third, and a database without named locks */

foreach ( array( '1.125' => 1.125, '0.333' => 0.333, '2.5' => 2.5, '1,250' => 1250.0, '0.00004' => null, '1.12345' => null, '1.' => null ) as $typed => $is ) {
	is_same( $is, ZEST_Line_Edits::parse_num( (string) $typed, false ), "a quantity: {$typed}" );
}
is_same( array( 1.13, null, 12.5 ), array( ZEST_Line_Edits::parse_num( 1.125 ), ZEST_Line_Edits::parse_num( '1.125' ), ZEST_Line_Edits::parse_num( '12.50' ) ), 'a price has its cents and no more' );
$r = make();
is_same( array( true, '1.125', array( 945.0, 945.0 ) ), array( by_hand( $r, array( array( 'type' => 'qty', 'line' => 1, 'to' => '1.125' ) ) )[0], ZDZ_Test_FB::$ests[ (int) $r['id'] ]['lines'][1]['qty'], totals( $r ) ), 'an eighth more, here and there' );
$profile = get_option( ZDZ_Business_Profile::OPTION );
update_option( ZDZ_Business_Profile::OPTION, array( 'locale' => array( 'currency' => 'EUR', 'number_format' => '1.234,56' ) ) );
ZDZ_Business_Profile::flush();
is_same( array( 0.333, 1.125, null ), array( ZEST_Line_Edits::parse_num( '0,333', false ), ZEST_Line_Edits::parse_num( '1,125', false ), ZEST_Line_Edits::parse_num( '1.125', false ) ), 'with a decimal comma; what can be read in two ways is asked' );
update_option( ZDZ_Business_Profile::OPTION, $profile );
ZDZ_Business_Profile::flush();
$r                   = make();
$site->db()->fail    = array( '/GET_LOCK/' );
$b                   = by_hand( $r, array( array( 'type' => 'qty', 'line' => 0, 'to' => '4' ) ) );
$site->db()->fail    = array();
is_same( array( true, 'Widget, white: 4 x 300.00' ), array( $b[0], lines_there( $r )[0] ), 'without named locks it is saved' );

all_checked();
