<?php
/**
 * The homeowner of an opened Project, a repair logged from somebody's own photos, and what was added lately: who sees which of
 * it, what an administrator can put right, and that nothing is ever joined, shown, or saved twice by mistake.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-projects-homes-repair.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/projects-kit.php';
$root = dirname( __DIR__, 4 );
require_once $root . '/zorderz/inc/class-zdz-capabilities.php';
foreach ( array( 'class-zjob-sealed', 'class-zjob-project-parts', 'parts/class-zjob-part-homes', 'parts/class-zjob-part-repair', 'parts/class-zjob-part-activity' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/' . $f . '.php';
}
foreach ( array( "billing_cust_id VARCHAR(50) NOT NULL DEFAULT ''", "crm_contact_id VARCHAR(50) NOT NULL DEFAULT ''" ) as $col ) {
	$wpdb->query( 'ALTER TABLE wp_zest_estimates ADD COLUMN ' . $col );
}
$wpdb->make( "CREATE TABLE wp_zest_invoices (
	id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
	invoice_number VARCHAR(50) NOT NULL DEFAULT '',
	source_estimate_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
	customer_zip VARCHAR(20) NOT NULL DEFAULT '',
	total_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
	amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0,
	status VARCHAR(20) NOT NULL DEFAULT 'draft',
	doc_date DATE NULL DEFAULT NULL,
	created_at DATETIME NULL DEFAULT NULL,
	PRIMARY KEY  (id)
) " . $wpdb->get_charset_collate() . ';' );
ZJOB_Part_Homes::install();
ZJOB_Part_Homes::init();
ZJOB_Part_Repair::init();
ZJOB_Repair_Log::init();
$new = static function (): void { flush_all(); ZJOB_Part_Homes::flush_memo(); ZJOB_Repair_Log::flush_memo(); };
$opened = static function ( string $pid, int $who, string $part ) use ( $new ) {
	$new();
	$was           = $GLOBALS['me'];
	$GLOBALS['me'] = $who;
	$r             = ZJOB_Project_Parts::detail( Zjob_Project::get( $pid ), array(), $who, array() )[ $part ] ?? null;
	$GLOBALS['me'] = $was;
	return $r;
};
$tabs = static function ( $d ): array { $x = array_column( $d['tabs'] ?? array(), 'id' ); sort( $x ); return $x; };
$sort = static function ( array $x ): array { sort( $x ); return $x; };

$GLOBALS['caps'] = array( 'zdz_access_app' );
$C = array( 42.5, -73.5 );
$H = '12 Sample St, Springfield, NY 10001';
place( $H, $C );
place( '80 Example Ave, Springfield, NY 10001', away( $C, 3000.0 ) );
list( $e1, $A ) = quote( ALEX, 'Casey Sampelton', '12 Sample St', array( 'doc_number' => '1001', 'crm_contact_id' => '500', 'created_at' => '2026-09-01 09:00:00' ) );
list( $e2, $B ) = quote( JORDAN, 'Casey Sampelton', '12 Sample Street', array( 'doc_number' => '1002', 'crm_contact_id' => '500', 'created_at' => '2026-10-01 09:00:00' ) );
list( $e3, $O ) = quote( ALEX, 'Casey Sampelton', '80 Example Ave', array( 'doc_number' => '1003', 'crm_contact_id' => '500' ) );
list( $e4, $N ) = quote( ALEX, 'Riley Sampleford', '12 Sample St', array( 'doc_number' => '1004', 'crm_contact_id' => '501' ) );
foreach ( array( $A, $B, $O, $N ) as $p ) { ZJOB_Project_Locate::refresh( $p ); }

section( 'The homeowner' );
$d = $opened( $A, MORGAN, 'homes' );
same( $sort( array( $A, $B ) ), $tabs( $d ), 'the two estimates of one customer at one street are tabs; the neighbour in the same house is not' );
same( array( 'Estimate 1002', 'Estimate 1001' ), array_column( $d['tabs'], 'name' ), 'the newest first, by its number' );
same( array( $A ), array_values( array_filter( array_map( static function ( $t ) { return $t['on'] ? $t['id'] : ''; }, $d['tabs'] ) ) ), 'the opened one is marked' );
same( array( $O ), array_column( $d['places'], 'id' ), 'their other property is named' );
on_step( $A, 'installer', SAM );
same( array(), $tabs( $opened( $A, SAM, 'homes' ) ), 'somebody who may not open the other estimate is not told of it' );
$d = $opened( $A, ALEX, 'homes' );
same( array( $O ), array_column( $d['places'], 'id' ), 'a salesperson is told of their own at the other house' );
same( null, $d['invoices'], 'no invoice of the customer for a salesperson' );
ok( empty( $d['can_split'] ), 'nor the button that takes one out' );

section( 'Kept apart by hand' );
ok( is_wp_error( ZJOB_Part_Homes::split( $B, true, ALEX ) ), 'only an administrator takes one out' );
$r = ask( array( 'ZJOB_Part_Homes', 'ajax_split' ), MORGAN, array( 'project_id' => $B, 'apart' => '1' ) );
same( true, $r->ok, 'an administrator does' );
$d = $opened( $B, MORGAN, 'homes' );
same( array( array(), true ), array( $tabs( $d ), $d['split'] ), 'it stands by itself and says so' );
ok( ! in_array( $B, $tabs( $opened( $A, MORGAN, 'homes' ) ), true ), 'and is no tab of the other' );
$keys = ZJOB_Project_Locate::rows( array( $A, $B ) );
ok( $keys[ $A ]['home_key'] !== $keys[ $B ]['home_key'], 'the list shows two cards' );
ask( array( 'ZJOB_Part_Homes', 'ajax_split' ), MORGAN, array( 'project_id' => $B, 'apart' => '1' ) );
same( '1', (string) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ZJOB_Part_Homes::table() ), 'taken out twice is taken out once' );
ask( array( 'ZJOB_Part_Homes', 'ajax_split' ), MORGAN, array( 'project_id' => $B, 'apart' => '0' ) );
same( $sort( array( $A, $B ) ), $tabs( $opened( $A, MORGAN, 'homes' ) ), 'and put back, it is with the other again' );
same( false, ask( array( 'ZJOB_Part_Homes', 'ajax_split' ), DEVICE, array( 'project_id' => $B, 'apart' => '1' ) )->ok, 'never from the shared device' );
same( false, ask( array( 'ZJOB_Part_Homes', 'ajax_split' ), VIEWER, array( 'project_id' => $B, 'apart' => '1' ) )->ok, 'nor in Privacy View' );

section( 'Every invoice of the customer' );
$GLOBALS['people'][ MORGAN ][1] = array( 'administrator' );
foreach ( array( array( 'INV-1', $e1, '10001', 500, 200, 'sent', '2026-09-20' ), array( 'INV-2', $e3, '10999', 900, 0, 'sent', '2026-10-20' ), array( 'INV-3', $e2, '10001', 80, 80, 'paid', '2026-10-21' ), array( 'INV-4', $e2, '10001', 70, 0, 'void', '2026-10-22' ), array( 'INV-5', $e4, '10001', 60, 0, 'sent', '2026-10-23' ) ) as $i ) {
	$wpdb->insert( 'wp_zest_invoices', array( 'invoice_number' => $i[0], 'source_estimate_id' => $i[1], 'customer_zip' => $i[2], 'total_amount' => $i[3], 'amount_paid' => $i[4], 'status' => $i[5], 'doc_date' => $i[6] ) );
}
$d = $opened( $A, MORGAN, 'homes' );
same( array( 'INV-3', 'INV-1' ), array_column( (array) $d['invoices'], 'number' ), 'at this property, newest first; not the other house\'s, not a void one, and not the neighbour\'s' );
same( array( '', '300.00' ), array_column( (array) $d['invoices'], 'due' ), 'with what is still owed' );
same( null, $opened( $A, CASEY, 'homes' )['invoices'] ?? null, 'the office, which does not see the company\'s revenue, has none' );

section( 'A repair from the photos of today' );
$today = gmdate( 'Y-m-d' );
$GLOBALS['options'][ ZJOB_Repair_Log::OPTION ] = 1;
$GLOBALS['options'][ ZJOB_Repair_Log::OPT_PRODUCTS ] = array( 'hall' => 'Hall lamp', 'lamp' => 'Lamp' );
$GLOBALS['options'][ ZJOB_Repair_Log::OPT_WORK ] = array( 'cord' => 'New cord', 'paint' => 'Painted' );
$job = job( $e1, ALEX, SAM, 'Casey Sampelton', $H, array( 'status' => 'done' ) );
ZJOB_Project_Locate::refresh( $A );
$say  = static function ( int $by, ?array $at, string $hm, $acc = 8 ) use ( $today ): int { return photo( $by, $at, "$today $hm:00", array( 'meta' => null === $acc ? array() : array( 'gps_accuracy' => $acc, 'accuracy' => $acc, 'gps' => array( 'accuracy' => $acc ) ) ) ); };
$p1 = $say( BLAKE, away( $C, 5.0 ), '00:01' );
$p2 = $say( BLAKE, away( $C, 8.0 ), '00:02' );
$p3 = $say( BLAKE, away( $C, 3005.0 ), '00:03' );
$px = $say( SAM, $C, '00:02' );
photo( BLAKE, $C, '2026-10-01 10:00:00' );
$new();
$day = ZJOB_Repair_Log::photos_today( BLAKE );
same( array( $p3, $p2, $p1 ), array_column( $day['photos'], 'media_id' ), 'their own of today, the newest first; nobody else\'s and no older one' );
same( array( array( $p3 ), array( $p2, $p1 ) ), array_column( $day['visits'], 'media_ids' ), 'two houses are two visits' );
ok( ! isset( $day['photos'][0]['lat'] ), 'the page is not told where' );
same( 'good', $day['photos'][1]['fix'], 'only how good the place is' );
$r = ask( array( 'ZJOB_Repair_Log', 'ajax_houses' ), BLAKE, array( 'media_ids' => "$p1,$p2" ) );
same( array( true, array( '12 Sample St' ), array( 'match' ) ), array( $r->ok, array_column( $r->data['houses'] ?? array(), 'street' ), array_column( $r->data['houses'] ?? array(), 'verdict' ) ), 'the house they were taken at is offered, by its street' );
ok( false === strpos( (string) json_encode( $r->data ), 'Sampelton' ), 'and never by a name' );
$key  = (string) ( $r->data['houses'][0]['key'] ?? '' );
$send = array( 'photos' => '1', 'media_ids' => "$p1,$p2", 'house' => $key, 'product' => 'hall', 'work' => 'cord,paint,none', 'note' => 'gate code 4321', 'token' => 'abcdefgh1234' );
$log  = array( 'ZJOB_Repair_Log', 'ajax' );
same( 'Tap what you repaired.', ask( $log, BLAKE, array( 'product' => 'roof' ) + $send )->data['message'] ?? '', 'what was repaired is one of the business\'s own' );
same( 'Pick from your own photos of today.', ask( $log, BLAKE, array( 'media_ids' => (string) $px ) + $send )->data['message'] ?? '', 'somebody else\'s photo is not taken' );
same( 'That house is not near these photos. Pick again, or type the street.', ask( $log, BLAKE, array( 'media_ids' => (string) $p3 ) + $send )->data['message'] ?? '', 'nor a house they were not at' );
same( false, ask( $log, DEVICE, $send )->ok, 'never from the shared device' );
same( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ZJOB_Repair_Log::table() ), 'and none of these made anything' );

// Two customers are known at 12 Sample St: which of them it was is not guessed.
$r1 = ask( $log, BLAKE, $send );
same( array( true, false ), array( $r1->ok, $r1->data['joined'] ?? null ), 'saved, on a card of its own while two customers are known at that house' );
$R   = (string) ( $r1->data['project_id'] ?? '' );
$rec = ZJOB_Repair_Log::records( array( $R ) )[ $R ] ?? array();
same( array( 'two_homes', 'hall', 'cord,paint', "$p1,$p2" ), array( $rec['join_why'] ?? '', $rec['product'] ?? '', $rec['work'] ?? '', $rec['media_ids'] ?? '' ), 'with why, what was done, and its photos' );
$r2 = ask( $log, BLAKE, $send );
same( array( true, $R, 1 ), array( $r2->ok, (string) ( $r2->data['project_id'] ?? '' ), (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ZJOB_Repair_Log::table() ) ), 'the same press sent twice is one repair' );
ok( false !== strpos( ask( $log, BLAKE, array( 'token' => 'zzzzzzzz9999' ) + $send )->data['message'] ?? '', 'already on' ), 'and a photo is on one repair only' );
$d = $opened( $R, BLAKE, 'repair' );
same( array( 'Hall lamp - New cord, Painted', 'Blake Example', '', array() ), array( $d['did'], $d['by'], $d['why'], $d['homes'] ), 'they see what they did, and not why it stands alone' );
$d = $opened( $R, MORGAN, 'repair' );
ok( $d['can_join'] && '' !== $d['why'] && in_array( $A, array_column( $d['homes'], 'id' ), true ) + in_array( $B, array_column( $d['homes'], 'id' ), true ) >= 1, 'an administrator does, with the homes it could be of', $d );
$to = $d['homes'][0]['id'];
same( false, ask( array( 'ZJOB_Repair_Log', 'ajax_join' ), BLAKE, array( 'project_id' => $R, 'to' => $to ) )->ok, 'only an administrator joins it' );
same( true, ask( array( 'ZJOB_Repair_Log', 'ajax_join' ), MORGAN, array( 'project_id' => $R, 'to' => $to ) )->ok, 'and does' );
ok( in_array( $R, $tabs( $opened( $to, MORGAN, 'homes' ) ), true ), 'then it is a tab of that home', $opened( $to, MORGAN, 'homes' ) );
ok( ! empty( $opened( $R, MORGAN, 'repair' )['joined'] ), 'and says so' );
same( 1, count( preg_grep( '/^Hall lamp/', array_column( $opened( $to, MORGAN, 'homes' )['tabs'], 'sub' ) ) ), 'with what was repaired' );
same( '', ZJOB_Repair_Log::kind_for( $rec ), 'a repair counts as no kind of project of its own' );
$GLOBALS['options']['zjob_project_types'] = array( 'hall' => 'Hall lamps' );
ZJOB_Project_Types::flush_memo();
same( 'hall', ZJOB_Repair_Log::kind_for( $rec ), 'unless the entry has the key of one' );
unset( $GLOBALS['options']['zjob_project_types'] );
ZJOB_Project_Types::flush_memo();
ok( ! Zjob_Project_Visibility::may_view_project( BLAKE, Zjob_Project::get( $to ) ), 'joining shows them nothing more than their own repair' );
$new();
$line = ZJOB_Project_Parts::cards( array( $R, $A ), MORGAN );
ok( 0 === strpos( $line[ $R ]['repair']['line'] ?? '', 'Repair: Hall lamp' ) && ! isset( $line[ $A ]['repair'] ), 'its card says it is a repair, and no other does', $line );

section( 'A house with one customer' );
$j3 = job( $e3, ALEX, SAM, 'Casey Sampelton', '80 Example Ave, Springfield, NY 10001', array( 'status' => 'done' ) );
ZJOB_Project_Locate::refresh( $O );
$new();
$k3 = ZJOB_Repair_Log::houses_for( BLAKE, array( $p3 ) )['houses'][0]['key'] ?? '';
$r3 = ask( $log, BLAKE, array( 'media_ids' => (string) $p3, 'house' => $k3, 'token' => 'abcdefgh7777' ) + $send );
same( array( true, true ), array( $r3->ok, $r3->data['joined'] ?? null ), 'the repair is with that home by itself' );
same( $O, ZJOB_Repair_Log::records( array( $r3->data['project_id'] ) )[ $r3->data['project_id'] ]['joined_to'], 'and follows its job' );
list( $e5, $V ) = quote( ALEX, 'Robin Exampleton', '9 Example Rd', array( 'doc_number' => '1005', 'crm_contact_id' => '502' ) );
place( '9 Example Rd, Springfield, NY 10001', away( $C, 9000.0 ) );
job( $e5, ALEX, SAM, 'Robin Exampleton', '9 Example Rd, Springfield, NY 10001', array( 'status' => 'done' ) );
ZJOB_Project_Locate::refresh( $V );
$vague = $say( BLAKE, away( $C, 9004.0 ), '00:09', 400 );
$new();
$h = ZJOB_Repair_Log::houses_for( BLAKE, array( $vague ) );
same( array( array(), 1 ), array( $h['houses'], $h['more'] ), 'a photo that only roughly says where shows nobody a street they do not know; there is one is all it says' );

section( 'Typed' );
same( false, ask( $log, SAM, array( 'customer' => 'Robin Exampleton', 'street' => '', 'what' => 'Lamp out' ) )->ok, 'the street is asked for' );
$r4 = ask( $log, SAM, array( 'customer' => 'Robin Exampleton', 'street' => '5 Example Rd', 'what' => 'Lamp out', 'token' => 'abcdefgh5555' ) );
same( array( true, 'Lamp out' ), array( $r4->ok, $opened( (string) $r4->data['project_id'], SAM, 'repair' )['said'] ?? '' ), 'the words are kept' );
same( 'It was typed, without photos that say where.', $opened( (string) $r4->data['project_id'], MORGAN, 'repair' )['why'], 'and an administrator is told why it stands alone' );
same( 'Repair: Lamp out', ZJOB_Project_Parts::cards( array( (string) $r4->data['project_id'] ), SAM )[ $r4->data['project_id'] ]['repair']['line'] ?? '', 'and its card begins with them' );
$GLOBALS['options'][ ZJOB_Repair_Log::OPTION ] = 0;
same( false, ask( $log, SAM, array( 'customer' => 'Robin Exampleton', 'street' => '6 Example Rd', 'what' => 'x' ) )->ok, 'switched off, nobody logs one' );

section( 'What was added lately' );
$act = array( 'ZJOB_Part_Activity', 'ajax' );
$m   = ask( $act, MORGAN, array() )->data;
ok( count( $m['items'] ) >= 5 && in_array( BLAKE, array_column( $m['people'], 'id' ), true ), 'whoever runs the business sees everybody\'s, and may choose one' );
$one = ask( $act, MORGAN, array( 'user' => (string) SAM ) )->data;
same( array( array( $px ), 'Sam Example' ), array( array_column( $one['items'], 'media_id' ), $one['title'] ), 'one person\'s' );
$GLOBALS['meta'][ BLAKE ] = array( 'zdz_data_permissions' => array( 'view_others_data' => 'deny' ) );
$b = ask( $act, BLAKE, array( 'user' => (string) SAM ) )->data;
ok( ! in_array( $px, array_column( $b['items'], 'media_id' ), true ) && array() === $b['people'] && count( $b['items'] ) > 2, 'everybody else sees their own, whatever they ask for' );
$at = array_column( $b['items'], 'projects', 'media_id' );
same( array( $R ), array_column( $at[ $p1 ], 'id' ), 'a photo says the Project it was put on, for whoever may open it' );
ok( false === strpos( (string) json_encode( $at ), 'Sampelton' ), 'and no name' );
same( false, ask( $act, DEVICE, array() )->ok, 'never on the shared device' );
same( false, ask( $act, VIEWER, array() )->ok, 'nor in Privacy View' );
$GLOBALS['no_app'][ BLAKE . ':projects' ] = true;
same( false, ask( $act, BLAKE, array() )->ok, 'nor without the Projects app' );
unset( $GLOBALS['no_app'][ BLAKE . ':projects' ] );
for ( $i = 0; $i < 31; $i++ ) { photo( ROBIN, null, '2026-10-02 10:00:' . sprintf( '%02d', $i ) ); }
$r1 = ask( $act, MORGAN, array( 'user' => (string) ROBIN ) )->data;
$r2 = ask( $act, MORGAN, array( 'user' => (string) ROBIN, 'offset' => '30' ) )->data;
same( array( 30, true, 1, false ), array( count( $r1['items'] ), $r1['more'], count( $r2['items'] ), $r2['more'] ), 'thirty at a time, and the rest when asked' );

finish();
