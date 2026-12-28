<?php
/**
 * What the business puts on every estimate, how it rounds, and what was changed: said on the estimate, whatever is connected.
 *
 *   1. a business with nothing but this app has its own lines on its estimates from the first save on, and never twice when a
 *      billing system or the Document desk comes later
 *   2. a price that the rounding changed is said, with the price that was asked for; one that it left alone is not
 *   3. the list of changes has every change once, whoever made it and by whichever road
 *   4. a line put on under "Edit lines" stands above the lines the business ends with
 *
 * Standalone (its own PHP process). Nothing leaves it. Run: php tests/unit/test-estimate-whole-story.php
 *
 * @package Zorderz\Tests
 */

require __DIR__ . '/support/estimate-change-bed.php';

$house = array( 'estimate' => array( 'trailing' => array( array( 'text' => 'Delivery', 'price' => 45, 'only_if' => 'has_priced_line' ), array( 'text' => 'Thank you for your order' ) ) ) );
$round = static function ( float $by, string $how = 'ceil' ): array { return array( 'rounding' => array( 'price' => array( 'increment' => $by, 'mode' => $how ) ) ); };
$names = static function ( array $r ): array { return array_column( items( $r ), 'description' ); };
$sum   = static function ( array $r ): float { return ZEST_Doc_Renderer::row_total( row( $r ) ); };
$yes   = static function ( array $r ): array { return ZEST_Approve::approve( row( $r ), ALEX, array( 'language_ok' => 'yes' ) ); };
$all   = array( 'Widget', 'Fitting', 'Delivery', 'Thank you for your order' );
/** One from before 2.2: its row has none of the business's own lines, and does not say that it has. */
$older = static function ( array $r ): array {
	$own = array_values( array_filter( items( $r ), static function ( $l ) { return empty( $l['is_metadata'] ); } ) );
	$GLOBALS['wpdb']->update( 'wp_zest_estimates', array( 'items_json' => json_encode( $own ), 'item_count' => count( $own ), 'house_lines' => 0 ), array( 'id' => (int) $r['row_id'] ) );
	return $r;
};
$without = static function ( string $name ): callable { return static function ( $l ) use ( $name ) { return array_values( array_filter( $l, static function ( $x ) use ( $name ) { return $name !== $x['description']; } ) ); }; };

/* 1. nothing but this app */

business( array(), $house );
ZDZ_Test_FB::$on = false;
$r = make();
is_same( array( $all, 1005.0, 1 ), array( $names( $r ), $sum( $r ), (int) row( $r )['house_lines'] ), 'made with no billing system: the business\'s own lines are on it, and counted' );
is_same( $all, array_column( ZEST_Doc_Renderer::from_estimate_row( row( $r ) )['items'], 'description' ), 'and on its page' );
$a = $yes( $r );
is_same( array( true, $all ), array( $a['ok'], $names( $r ) ), 'approved in one press: ' . $a['message'] );
$r = make();
$c = in_words( $r, $without( 'Delivery' ) );
is_same( array( true, 960.0 ), array( $c['ok'], $sum( $r ) ), 'one that is taken off in words is off' );
$a = $yes( $r );
is_same( array( true, 960.0 ), array( $a['ok'], $sum( $r ) ), 'and does not come back with the approval: ' . $a['message'] );
ZDZ_Test_FB::$on = true;   // a billing system is connected later
$a = $yes( $r );
is_same( array( true, array( 'Widget, white: 3 x 300.00', 'Fitting: 1.5 x 40.00', 'Thank you for your order: 1 x 0.00' ), array( 960.0, 960.0 ) ), array( $a['ok'], lines_there( $r ), totals( $r ) ), 'connected later, it goes there as it stands' );
ZDZ_Test_FB::$on = false;
$r               = make();
$yes( $r );
ZDZ_Test_FB::$on = true;
$a = $yes( $r );
is_same( array( true, array( 1005.0, 1005.0 ), 4 ), array( $a['ok'], totals( $r ), count( lines_there( $r ) ) ), 'each line once' );
ZDZ_Test_FB::$on = false;
$r = make();   // one that waits for its prices
$GLOBALS['wpdb']->update( 'wp_zest_estimates', array( 'items_json' => json_encode( array( li( 'Widget', '', 1, 0 ), li( 'Thank you for your order', '', 1, 0, array( 'is_metadata' => true ) ) ) ), 'house_lines' => 1 ), array( 'id' => (int) $r['row_id'] ) );
$c = in_words( $r, static function ( $l ) { $l[0]['unit_price'] = 300; return $l; } );
is_same( array( true, array( 'Widget', 'Delivery', 'Thank you for your order' ), 345.0 ), array( $c['ok'], $names( $r ), $sum( $r ) ), 'with its first price it comes on: ' . ( $c['error'] ?? '' ) );
$r = $older( make() );
$a = $yes( $r );
is_same( array( false, 'moved', $all, 1005.0 ), array( $a['ok'], $a['code'], $names( $r ), $sum( $r ) ), 'one from before: they come on, and the person looks at it again: ' . $a['message'] );
$a = $yes( $r );
is_same( array( true, 1005.0 ), array( $a['ok'], $sum( $r ) ), 'then it is approved' );
foreach ( array( 'in words', 'by hand' ) as $how ) {   // an older one that somebody typed them on, and takes one off again
	foreach ( array( $all, array( 'Widget', 'Fitting', 'Delivery' ) ) as $had ) {
		$r = make();
		$GLOBALS['wpdb']->update( 'wp_zest_estimates', array( 'items_json' => json_encode( array_values( array_filter( items( $r ), static function ( $l ) use ( $had ) { return in_array( $l['description'], $had, true ); } ) ) ), 'house_lines' => 0 ), array( 'id' => (int) $r['row_id'] ) );
		'in words' === $how ? in_words( $r, $without( 'Delivery' ) ) : by_hand_here( $r, array( array( 'type' => 'remove', 'line' => 2 ) ) );
		$is = array_values( array_diff( $had, array( 'Delivery' ) ) );
		$a  = $yes( $r );
		is_same( array( true, $is, 960.0 ), array( $a['ok'], $names( $r ), $sum( $r ) ), "a line of the business that was taken off {$how} does not come back with the approval: " . $a['message'] );
	}
}
$r = $older( make() );
in_words( $r, static function ( $l ) { $l[0]['quantity'] = 4; return array_slice( $l, 0, 2 ); } );
$a = $yes( $r );
is_same( array( false, 'moved' ), array( $a['ok'], $a['code'] ), 'one that never had them, changed otherwise, still gets them: ' . $a['message'] );
business( array( array( 'VAT', 20, true ) ), $house );
is_same( 1206.0, $sum( make() ), 'with the tax the business lists' );
business();
is_same( array( 'Widget', 'Fitting' ), $names( make() ), 'a business without such lines notices nothing of it' );
ZDZ_Test_FB::$on = true;

/* 2. what the rounding did */

$to = static function ( float $price ): callable { return static function ( $l ) use ( $price ) { $l[0]['unit_price'] = $price; return $l; }; };
business( array(), $round( 5 ) );
$r = make( array( li( 'Lamp', '', 2, 45 ), li( 'Shade', '', 1, 20 ) ) );
$c = card( $r, $to( 41.30 ) );
is_same( array( true, array(), array( 'Your business rounds its prices up to the next $5.00, so $41.30 for "Lamp" is $45.00.' ) ), array( $c['ok'], $c['said'], $c['rounded'] ?? null ), 'a price that comes out as it stood: why' );
is_same( array(), $c['warnings'], 'and it is no warning, so the chat still puts the change up' );
$c = card( $r, static function ( $l ) { $l[0]['unit_price'] = 51; $l[1]['quantity'] = 2; return $l; } );
is_same( array( 2, array( 'Your business rounds its prices up to the next $5.00, so $51.00 for "Lamp" is $55.00.' ) ), array( count( $c['said'] ), $c['rounded'] ), 'beside another change, too' );
is_same( array(), card( $r, $to( 50 ) )['rounded'], 'a price that needs no rounding: nothing is said' );
is_same( array(), card( $r, static function ( $l ) { $l[1]['quantity'] = 3; return $l; } )['rounded'], 'nor where no price was asked for' );
business( array(), $round( 5, 'floor' ) );
has( 'down to the last $5.00, so $49.00 for "Lamp" is $45.00.', card( $r, $to( 49 ) )['rounded'][0] ?? '', 'one that rounds down' );
business( array(), $round( 5, 'round' ) );
has( 'to the nearest $5.00, so $51.00 for "Lamp" is $50.00.', card( $r, $to( 51 ) )['rounded'][0] ?? '', 'and one that rounds to the nearest' );
business( array(), $round( 5 ) );
$many = make( array_map( static function ( $n ) { return li( 'Lamp ' . $n, '', 1, 100 ); }, range( 1, 7 ) ) );
$c    = card( $many, static function ( $l ) { foreach ( $l as $k => $x ) { $l[ $k ]['unit_price'] = 101 + $k; } return $l; } );
is_same( array( 4, 'Your business rounds its prices, and that changed 3 more here.' ), array( count( $c['rounded'] ), $c['rounded'][3] ?? '' ), 'many at once are not a page of sentences' );
$p = array( 'user_id' => ALEX, 'estimate_number' => $r['number'], 'instruction' => 'change it' );
ZDZ_Test_Change_Model::$does = $to( 41.30 );
$v = ZEST_Chat_Card::preview_change( $p );
is_same( array( false, true ), array( $v['ok'], false !== strpos( (string) $v['message'], 'so $41.30 for "Lamp" is $45.00.' ) ), 'in the chat, a change that comes to nothing says why: ' . ( $v['message'] ?? '' ) );
ZDZ_Test_Change_Model::$does = $to( 51 );
$v = ZEST_Chat_Card::preview_change( $p );
is_same( array( true, true ), array( $v['ok'], in_array( 'Your business rounds its prices up to the next $5.00, so $51.00 for "Lamp" is $55.00.', $v['lines'] ?? array(), true ) ), 'and the card of one that changes something has it' );
$new = array( 'user_id' => ALEX, 'customer' => array( 'name' => 'Morgan Example', 'email' => 'morgan@example.com' ), 'line_items' => array( li( 'Lamp', '', 2, 41.30 ) ) );
$v   = ZEST_Chat_Card::preview_make( $new );
has( 'so $41.30 for "Lamp" is $45.00.', implode( "\n", $v['lines'] ?? array( $v['message'] ?? '' ) ), 'a new one in the chat' );
business();
is_same( array(), card( $r, $to( 41.30 ) )['rounded'], 'a business that rounds nothing hears nothing' );

/* 3. every change, once */

$people = array( ALEX => (string) get_userdata( ALEX )->display_name );
/** The list on the sheet of an estimate, oldest first: [ what, who has a name, when it was ]. */
$list = static function ( array $r, bool $money = true ): array {
	$row = row( $r );
	$all = '' !== (string) $row['billing_doc_id'] && ZDZ_Test_FB::$on ? ZEST_Billing_View::changes_of( ZDZ_Test_FB::$ests[ (int) $row['billing_doc_id'] ], 'estimate', $money ) : ZEST_Changes::here( $row, $money );
	return array_reverse( $all['history'] );
};
$what = static function ( array $r ) use ( $list ): array { return array_column( $list( $r ), 'what' ); };
$three = static function ( $l ) { $l[0]['quantity'] = 4; return $l; };

foreach ( array( 'with a billing system' => true, 'with nothing but this app' => false ) as $how => $on ) {
	ZDZ_Test_FB::$on = $on;
	business( array(), $house );
	$r = make();
	is_same( array(), $what( $r ), "nothing changed yet ({$how})" );
	$c = in_words( $r, $three );
	$c = in_words( $r, $without( 'Delivery' ) );
	$on ? by_hand( $r, array( array( 'type' => 'qty', 'line' => 1, 'to' => '2' ) ) ) : by_hand_here( $r, array( array( 'type' => 'qty', 'line' => 1, 'to' => '2' ) ) );
	is_same( array( 'Line 1 (Widget): quantity 3 to 4', 'Line 3 removed: Delivery (quantity 1)', 'Line 2 (Fitting): quantity 1.5 to 2' ), $what( $r ), "in words, in words, and by hand ({$how})" );
	$l = $list( $r );
	is_same( array( 3, 3 ), array( count( array_filter( array_column( $l, 'who' ), static function ( $w ) use ( $people ) { return false !== strpos( $w, $people[ ALEX ] ); } ) ), count( array_filter( array_column( $l, 'when' ), 'strlen' ) ) ), "each with who and when ({$how})" );
	is_same( 3, count( array_unique( array_column( $l, 'save' ) ) ), "three saves ({$how})" );
	$card = card( $r, static function ( $l ) { $l[0]['quantity'] = 5; return $l; } );
	confirm( $r, $card );
	confirm( $r, $card );
	is_same( 4, count( $what( $r ) ), "one press twice is one change ({$how})" );
	$card = card( $r, static function ( $l ) { return $l; } );
	confirm( $r, $card );
	is_same( 4, count( $what( $r ) ), "a change that changes nothing is none ({$how})" );
	$put = ZEST_Put_Lines::put( row( $r ), array( 'line_items' => array( li( 'Widget', 'white', 5, 300 ), li( 'Sign', '', 1, 80 ) ), 'notes' => 'Ring twice.', 'customer' => array() ), ALEX, true );
	$now = array_slice( $what( $r ), 4 );
	is_same( array( true, 1, 1, 1 ), array( $put['ok'], count( preg_grep( '/added: Sign/', $now ) ), count( preg_grep( '/removed: Fitting/', $now ) ), count( preg_grep( '/\ANotes changed\z/', $now ) ) ), "lines that were read and put on it ({$how}): " . implode( ' | ', $now ) );
	is_same( 0, count( preg_grep( '/[$]|\d\.\d\d/', array_column( $list( $r, false ), 'what' ) ) ), "somebody who sees no prices reads none ({$how})" );
}

ZDZ_Test_FB::$on = false;   // changed here, and then the billing system gets it
business( array(), $house );
$r = make();
in_words( $r, $three );
by_hand_here( $r, array( array( 'type' => 'rate', 'line' => 1, 'to' => '50' ) ) );
ZDZ_Test_FB::$on = true;
$yes( $r );
$here = array( 'Line 1 (Widget): quantity 3 to 4', 'Line 2 (Fitting): price $40.00 to $50.00' );
is_same( array( true, $here ), array( '' !== row( $r )['billing_doc_id'], $what( $r ) ), 'what was changed before the billing system had it stays in the list' );
in_words( $r, $without( 'Fitting' ) );
is_same( array_merge( $here, array( 'Line 2 removed: Fitting (quantity 1.5)' ) ), $what( $r ), 'and what comes after stands with it' );
$q = make();
is_same( array(), $what( $q ), 'nobody else\'s list has it' );

$r = $older( make( array(), array( 'reference' => 'LAMP-9' ) ) );   // the business's own lines come on with the approval
ZDZ_Test_FB::$on = false;
$r = $older( make() );
$yes( $r );
$l = $list( $r );
is_same( array( array( 'Line 3 added: Delivery (quantity 1)', 'Line 4 added: Thank you for your order (quantity 1)' ), array( 'Your business puts this on every estimate.' ), true ), array( array_column( $l, 'what' ), array_values( array_unique( array_column( $l, 'reason' ) ) ), false !== strpos( $l[0]['who'] ?? '', $people[ ALEX ] ) ), 'lines that come on with an approval are in it, and why' );

ZDZ_Test_FB::$on = true;   // the answer to a change is lost: it is there after all
business();
$silent = static function (): void { ZDZ_Test_FB::$says = array( 'PUT /estimates' => 'lost' ); ZDZ_Test_FB::$then = array( 'PUT /estimates', static function () { ZDZ_Test_FB::$says += array( 'GET /estimates' => 'down' ); } ); };
$again  = static function (): void { ZDZ_Test_FB::$says = array(); ZDZ_Test_FB::$then = null; };
foreach ( array( 'pressed again', 'opened again' ) as $how ) {
	delete_option( ZEST_Lost_Answer::OPT );
	$r    = make();
	$card = card( $r, $three );
	$silent();
	$one = confirm( $r, $card );
	$again();
	is_same( array( false, array() ), array( $one['ok'], $what( $r ) ), 'an answer that was lost: the change is not in the list yet' );
	'pressed again' === $how ? confirm( $r, $card ) : ZEST_Lost_Answer::settle( 'estimate', ZEST_Billing_Doc::read( 'estimate', (string) $r['id'] ), CASEY, true );
	$l = $list( $r );
	is_same( array( 1, 'Line 1 (Widget): quantity 3 to 4', true ), array( count( $l ), $l[0]['what'] ?? '', false !== strpos( $l[0]['who'] ?? '', $people[ ALEX ] ) ), "{$how}: once, and whose it was" );
}
$r    = make();
$card = card( $r, $three );
ZDZ_Test_FB::$says = array( 'PUT /estimates' => array( 422, '{"response":{"errors":[{"errno":1002,"field":"lines","message":"no"}]}}' ) );
confirm( $r, $card );
$again();
is_same( array(), $what( $r ), 'a change that was refused is none' );

/* 4. a line put on by hand stands above what the business ends with */

$hook = array( 'type' => 'add', 'name' => 'Hook', 'qty' => '1', 'rate' => '3' );
$nail = array( 'type' => 'add', 'name' => 'Nail', 'qty' => '2', 'rate' => '1' );
foreach ( array( true, false ) as $on ) {
	ZDZ_Test_FB::$on = $on;
	business( array( array( 'VAT', 20, true ) ), $house );
	$r = make( array( li( 'Widget', 'white', 3, 300, array( 'notes' => 'use the long screws' ) ), li( 'Fitting', '', 1.5, 40 ) ) );
	$on ? by_hand( $r, array( $hook, $nail ) ) : by_hand_here( $r, array( $hook, $nail ) );
	is_same( array( 'Widget', 'Fitting', 'Hook', 'Nail', 'Delivery', 'Thank you for your order' ), $names( $r ), 'put on by hand' . ( $on ? ', there and here' : ', in this app alone' ) );
	is_same( array( 'use the long screws', 1212.0 ), array( items( $r )[0]['notes'] ?? '', $sum( $r ) ), 'each line keeps what it had, and it adds up' );
	is_same( array( 'Line 3 added: Hook', 'Line 4 added: Nail' ), array_map( static function ( $w ) { return substr( $w, 0, 18 ); }, $what( $r ) ), 'and the list says where it stands' );
	if ( $on ) {
		is_same( array( $names( $r ), array( 1212.0, 1212.0 ) ), array( array_map( static function ( $l ) { return explode( ',', explode( ':', $l )[0] )[0]; }, lines_there( $r ) ), totals( $r ) ), 'the same there' );
	}
}
business();
ZDZ_Test_FB::$on = true;
$r = make();
by_hand( $r, array( $hook ) );
is_same( array( 'Widget', 'Fitting', 'Hook' ), $names( $r ), 'a business that ends with nothing: last, as always' );

all_checked();
