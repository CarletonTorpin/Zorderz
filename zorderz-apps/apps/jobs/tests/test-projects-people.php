<?php
/**
 * The people of an opened Project, what was sold on it, reaching its customer, its teams, who hears of a note on it and who
 * sees the drawings on its photos: the real classes, on a database.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-projects-people.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/projects-kit.php';
$zorderz = dirname( __DIR__, 4 ) . '/zorderz/inc/';
foreach ( array( 'class-zdz-capabilities', 'class-zdz-doc-conventions', 'class-zdz-media-marks' ) as $f ) {
	require_once $zorderz . $f . '.php';
}
require_once $zorderz . 'class-zdz-sealed.php';
class ZPREP_Dashboard { public static function user_can_access( $uid ) { return RILEY === (int) $uid; } } // the preparation app is there, and one person works in it
foreach ( array( 'class-zjob-sealed', 'class-zjob-project-orders', 'class-zjob-project-parts', 'class-zjob-notify' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/' . $f . '.php';
}
foreach ( array( 'sold', 'people', 'teams', 'marks', 'reach' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/parts/class-zjob-part-' . $f . '.php';
}
require_once dirname( __DIR__, 2 ) . '/estimate/includes/class-zest-reach-words.php';
require_once dirname( __DIR__, 2 ) . '/estimate/includes/class-zest-reach-sold.php';
ZJOB_Project_Orders::install();
foreach ( array( 'billing_status INT', "reference VARCHAR(200) DEFAULT ''" ) as $col ) {
	$wpdb->query( 'ALTER TABLE wp_zest_estimates ADD COLUMN ' . $col );
}
ZJOB_Project_Parts::reset();
foreach ( array( 'Sold', 'People', 'Teams', 'Marks', 'Reach' ) as $c ) {
	call_user_func( array( 'ZJOB_Part_' . $c, 'init' ) );
}
ZJOB_Project_People::init();
ZJOB_Projects_Ajax::init();

/** Forget the request: a new one begins. */
$fresh = static function (): void {
	flush_all();
	ZJOB_Project_People::flush_memo();
	ZJOB_Installer_Suggest::flush_memo();
	ZJOB_Part_Sold::flush_memo();
	ZJOB_Part_Teams::flush_memo();
	ZJOB_Part_Marks::flush_memo();
	ZDZ_Capabilities::flush();
};
$as = static function ( int $uid, callable $do ) use ( $fresh ) {
	$GLOBALS['me'] = $uid;
	$fresh();
	return $do();
};
$post = static function ( string $action, int $uid, array $data, string $nonce = 'good' ) use ( $fresh ): Answer {
	$fresh();
	return ask( static function () use ( $action ) { do_action( 'wp_ajax_' . $action ); }, $uid, $data, $nonce );
};
$view = static function ( int $uid, string $pid ) use ( $as ): ?array {
	return $as( $uid, static function () use ( $uid, $pid ) { return ZJOB_Project_People::view( (array) Zjob_Project::get( $pid ), Zjob_Project::jobs_for( $pid ), $uid ); } );
};
$step = static function ( ?array $v, string $role ): array {
	return array_column( $v['roles'] ?? array(), null, 'role' )[ $role ] ?? array();
};
$set = static function ( int $actor, string $pid, string $role, int $uid ) use ( $as ) {
	return $as( $actor, static function () use ( $pid, $role, $uid, $actor ) { return ZJOB_Project_People::set( $pid, $role, $uid, $actor ); } );
};
$why = static function ( $r ): string { return is_wp_error( $r ) ? $r->get_error_code() . ': ' . $r->get_error_message() : 'saved'; };

$GLOBALS['meta'][ ALEX ]['zdz_salesperson_code'] = 'AE';
$codes_key = 'zdz_salesperson_code';
add_filter( 'zjob_sp_code_meta_keys', static function () use ( $codes_key ) { return array( $codes_key ); } );
$GLOBALS['options'][ ZJOB_My_Next::OWNERS_OPTION ] = array( 'order' => array( CASEY ), 'cut' => array( RILEY ), 'office' => array( CASEY ) );

$items = json_encode( array(
	array( 'description' => 'Desk lamp', 'sub_description' => "Kitchen, 12 x 24, USD 111.00 each\nGate code 4471#", 'quantity' => 3, 'unit_price' => 111, 'notes' => 'Brass base' ),
	array( 'description' => 'Fabric', 'dimensions' => '12 ft roll', 'quantity' => 12, 'unit' => 'ft', 'unit_price' => 4.5 ),
	array( 'description' => '', 'sub_description' => '' ),
) );
list( $eA, $A ) = quote( ALEX, 'Casey Exampleton', '12 Sample St', array( 'status' => 'accepted', 'accepted_at' => '2026-10-02 09:00:00', 'doc_number' => '1001', 'items_json' => $items, 'customer_phone' => '555-0101' ) );
list( $eB, $B ) = quote( JORDAN, 'Riley Sampleford', '3 Sample Ln', array( 'status' => 'sent', 'doc_number' => '1002', 'items_json' => $items ) );
$jA = job( $eA, ALEX, SAM, 'Casey Exampleton', '12 Sample St, Springfield, NY 10001', array( 'component' => 'install', 'sp_code' => 'AE' ) );

/* ── What was sold ──────────────────────────────────────────────────────────────────────────────────────── */

section( 'What was sold' );
$sold = static function ( int $uid, string $pid ) use ( $as ) {
	return $as( $uid, static function () use ( $uid, $pid ) { return ZJOB_Projects_Ajax::detail_reply( $uid, $pid )['parts']['sold'] ?? null; } );
};
$s = $sold( MORGAN, $A );
same( array( true, 1, '1001', 2 ), array( $s['sold'], count( $s['papers'] ), $s['papers'][0]['estimate_num'], count( $s['papers'][0]['lines'] ) ), 'the accepted estimate, its lines, and none for a line that holds nothing' );
$l = $s['papers'][0]['lines'];
same( array( 'Desk lamp', 'Brass base', '12 x 24', 3, '', 111.0, 333.0 ), array( $l[0]['name'], $l[0]['note'], $l[0]['size'], $l[0]['qty'], $l[0]['unit'], $l[0]['rate'], $l[0]['total'] ), 'a line: what, its size out of its words, how many, and for an owner the price' );
same( array( '12 ft roll', 12, 'ft', 54.0 ), array( $l[1]['size'], $l[1]['qty'], $l[1]['unit'], $l[1]['total'] ), 'the size the estimate keeps, and what the line counts in' );
ok( false === strpos( json_encode( $s ), '4471' ), 'never an access code', $s );
$s = $sold( SAM, $A );
ok( isset( $s['papers'][0]['lines'][0] ) && null === $s['papers'][0]['totals'] && array( null, null ) === array( $s['papers'][0]['lines'][0]['rate'], $s['papers'][0]['lines'][0]['total'] ), 'whoever does the work reads the lines and no amount', $s );
same( 'Kitchen, 12 x 24', strtok( $s['papers'][0]['lines'][0]['detail'], "\n" ), 'nor one written into the words' );
same( 404, $post( 'zdz_jobs_project_detail', ROBIN, array( 'project_id' => $A ) )->code_, 'somebody who may not open the Project gets nothing' );
same( false, $sold( JORDAN, $B )['sold'], 'a quote nobody accepted is not called sold' );
$GLOBALS['me'] = MORGAN;
$fresh();
$x = ZJOB_Part_Sold::lines( (array) Zjob_Project::get( $A ), SAM );
same( array( array( 'Desk lamp', '12 x 24', 3, '', null ), array( 'Fabric', '12 ft roll', 12, 'ft', null ) ), array_map( static function ( $r ) { return array( $r['name'], $r['size'], $r['qty'], $r['unit'], $r['total'] ); }, $x ), 'as another part asks for it, for the person it names' );

/* ── The People block ───────────────────────────────────────────────────────────────────────────────────── */

section( 'Who is suggested, and why' );
$v = $view( ALEX, $A );
same( array( 'seller', 'installer', 'preparer' ), array_values( array_diff( array_column( $v['roles'], 'role' ), array( 'orderer' ) ) ), 'the steps of this Project; a second one of the work only when it has two parts' );
$c = $step( $v, 'seller' )['candidates'];
same( array( ALEX, array( 'Holds code AE', 'Wrote the estimate', 'Made a job of it' ) ), array( $c[0]['user_id'], $c[0]['why'] ), 'the salesperson, and every reason' );
$c = $step( $v, 'installer' )['candidates'];
same( SAM, $c[0]['user_id'], 'who holds its job comes first' );
same( array( 'Works in the field' ), array_column( $c, 'why', 'user_id' )[ ROBIN ] ?? null, 'and the rest of the field after' );
ok( ! array_intersect( array( DEVICE, RILEY ), array_column( $c, 'user_id' ) ), 'never the shared device, nor somebody of the shop', $c );
same( array( RILEY ), array_column( $step( $v, 'preparer' )['candidates'], 'user_id' ), 'who prepares in the shop' );
same( array( null, true, array() ), array( $step( $v, 'installer' )['confirmed'], $step( $v, 'installer' )['can_confirm'], $v['everyone'] ), 'nobody is confirmed until somebody confirms; the list of everybody is for administrators' );
same( null, $step( $v, 'installer' )['territories'], 'without Territories nothing speaks of it' );

section( 'Who may confirm, and whom' );
same( 'zjob_people_missing: That project is not available.', $why( $set( ROBIN, $A, 'installer', SAM ) ), 'not somebody who cannot open it' );
same( 'zjob_people_denied: You can confirm people only on jobs you are part of.', $why( $set( JORDAN, $A, 'installer', SAM ) ), 'nor a colleague who may only read it' );
same( 'zjob_people_missing: That project is not available.', $why( $set( ALEX, '01J8ZQ4T7M0000000000000009', 'installer', SAM ) ), 'and a Project that is not there reads the same' );
same( 'zjob_people_missing: That project is not available.', $why( $set( DEVICE, $A, 'installer', SAM ) ), 'never the shared device' );
same( 'zjob_people: That person is not one of the suggestions for this step.', $why( $set( ALEX, $A, 'preparer', JORDAN ) ), 'only a suggestion' );
same( 'zjob_people: That person cannot open this project, so it could not be their step. Give them a job or a visit on it first.', $why( $set( ALEX, $A, 'installer', ROBIN ) ), 'only somebody who can get to it' );
same( 'zjob_people: That person cannot take this step.', $why( $set( MORGAN, $A, 'installer', DEVICE ) ), 'whoever asks, never the device' );
same( 'zjob_people: That is not a step on a job.', $why( $set( ALEX, $A, 'chef', SAM ) ), 'nor a step that is none' );
same( 'zjob_people: That step is not on this project.', $why( $set( ALEX, $A, 'installer2', SAM ) ), 'nor one this Project has not' );
same( 'saved', $why( $set( ALEX, $A, 'installer', SAM ) ), 'the salesperson confirms who does the work' );
$n = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ZJOB_Project_People::table() );
same( array( 'saved', $n ), array( $why( $set( ALEX, $A, 'installer', SAM ) ), (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ZJOB_Project_People::table() ) ), 'pressed twice it is written once' );
$c = $step( $view( ALEX, $A ), 'installer' )['confirmed'];
same( array( SAM, 'Alex Example', true ), array( $c['user_id'], $c['by'], $c['able'] ), 'who confirmed, and that they can still do it' );
same( array(), ZJOB_Project_People::confirmed( $B ), 'on this Project only' );
same( 'zjob_people_missing: That project is not available.', $why( $set( RILEY, $A, 'preparer', RILEY ) ), 'the shop does not open every Project' );
same( 'saved', $why( $set( ALEX, $A, 'preparer', RILEY ) ), 'whoever prepares every job may be confirmed on it' );
same( array( true, false ), $as( RILEY, static function () use ( $A ) { $p = Zjob_Project::get( $A ); return array( Zjob_Project_Visibility::may_view_project( RILEY, $p ), Zjob_Project_Visibility::decide_money( RILEY, $p ) ); } ), 'and reads this one Project then, never its amounts' );
same( true, $step( $view( ALEX, $A ), 'preparer' )['confirmed']['able'], 'they can still do it' );
$r = $set( RILEY, $A, 'preparer', 0 );
same( 'saved', $why( $r ), 'they may say who prepares, on a Project they may open' );
$set( ALEX, $A, 'preparer', RILEY );
same( 'zjob_people_denied', is_wp_error( $r = $set( RILEY, $A, 'seller', ALEX ) ) ? $r->get_error_code() : 'saved', 'and no other step' );
$wpdb->query( "UPDATE wp_zdz_jobs SET assigned_user_id = " . ROBIN . " WHERE id = {$jA}" );
same( false, $step( $view( ALEX, $A ), 'installer' )['confirmed']['able'], 'once the job is somebody else\'s, being confirmed does not keep itself alive' );
$wpdb->query( "UPDATE wp_zdz_jobs SET assigned_user_id = " . SAM . " WHERE id = {$jA}" );
$GLOBALS['roster'][] = DEVIN;
$v = $view( MORGAN, $A );
same( 'saved', $why( $set( MORGAN, $A, 'installer', 0 ) ), 'an administrator clears it' );
same( null, $step( $view( ALEX, $A ), 'installer' )['confirmed'], 'and nobody is' );
same( 1, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . ZJOB_Project_People::table() . " WHERE role = 'installer' AND ended_at IS NOT NULL AND ended_by = " . MORGAN ), 'what was is kept, with who ended it' );

section( 'As the page asks' );
$a = $post( 'zjob_project_person', ALEX, array( 'project_id' => $A, 'role' => 'installer', 'user_id' => (string) SAM ) );
same( array( true, SAM ), array( $a->ok, $step( $a->data['people'] ?? null, 'installer' )['confirmed']['user_id'] ?? 0 ), 'the answer is the block, drawn anew' );
same( 403, $post( 'zjob_project_person', ALEX, array( 'project_id' => $A, 'role' => 'installer', 'user_id' => '0' ), 'bad' )->code_, 'a request without the page\'s nonce is refused' );
same( array( 404, 403, 403, 403 ), array( $post( 'zjob_project_person', ROBIN, array( 'project_id' => $A, 'role' => 'installer', 'user_id' => '0' ) )->code_, $post( 'zjob_project_person', JORDAN, array( 'project_id' => $A, 'role' => 'installer', 'user_id' => '0' ) )->code_,
	$post( 'zjob_project_person', DEVICE, array( 'project_id' => $A, 'role' => 'installer', 'user_id' => '0' ) )->code_, $post( 'zjob_project_person', VIEWER, array( 'project_id' => $A, 'role' => 'installer', 'user_id' => '0' ) )->code_ ), 'somebody who cannot open it, one who may only read it, the shared device, Privacy View' );
$GLOBALS['no_app'][ ALEX . ':projects' ] = true;
same( 403, $post( 'zjob_project_person', ALEX, array( 'project_id' => $A, 'role' => 'installer', 'user_id' => '0' ) )->code_, 'and somebody who does not hold Projects' );
$GLOBALS['no_app'] = array();
same( null, $as( VIEWER, static function () use ( $A ) { return ZJOB_Projects_Ajax::detail_reply( VIEWER, $A )['parts']['people'] ?? null; } ), 'in Privacy View there is no such block' );

section( 'Message' );
$GLOBALS['no_msg'] = true;
same( false, $step( $view( ALEX, $A ), 'installer' )['confirmed']['can_message'], 'no button without Messages' );
same( 409, $post( 'zjob_people_message', ALEX, array( 'project_id' => $A, 'user_id' => (string) SAM ) )->code_, 'and its door says so' );
$GLOBALS['no_msg'] = false;
class ZIM_DMs { public static $made = array(); public static function get_or_create_conversation( $a, $b ) { self::$made[] = array( $a, $b ); return 700 + $b; } }
class ZIM_Messages { public static $posted = 0; public static function post( ...$a ) { self::$posted++; } }
function zim_user_has_access( $u ) { return CASEY !== $u && empty( $GLOBALS['no_msg'] ); }
function zim_user_can_write( $u ) { return VIEWER !== $u; }
$a = $post( 'zjob_people_message', ALEX, array( 'project_id' => $A, 'user_id' => (string) SAM ) );
same( array( true, 'https://app.example.com/?zim_page=1&c=' . ( 700 + SAM ), 0 ), array( $a->ok, $a->data['url'] ?? '', ZIM_Messages::$posted ), 'their conversation is opened, and nothing is sent' );
same( 400, $post( 'zjob_people_message', ALEX, array( 'project_id' => $A, 'user_id' => (string) JORDAN ) )->code_, 'only somebody the block shows' );

/* ── Territories ────────────────────────────────────────────────────────────────────────────────────────── */

section( 'Territories suggests, a person confirms' );
$asked = array();
$says  = array( 'success' => true, 'mode' => 'live', 'user_id' => ROBIN, 'decision_id' => 9, 'why' => 'Covers 10001', 'others' => array( array( 'user_id' => SAM ), array( 'user_id' => 999 ) ) );
add_filter( 'zdz_register_capabilities', static function ( $caps ) use ( &$asked, &$says ) {
	$caps['territories.installer_for'] = array( 'callable' => static function ( $args ) use ( &$asked, &$says ) { $asked[] = $args; return $says; }, 'descriptor' => array( 'verb' => 'territories.installer_for', 'summary' => 'Who does it', 'side_effect' => false, 'min_tier' => 'viewer' ) );
	return $caps;
} );
$told = array();
add_action( 'zjob_installer_confirmed', static function ( ...$a ) use ( &$told ) { $told[] = $a; }, 10, 4 );
$set( MORGAN, $A, 'installer', 0 );
$v = $view( MORGAN, $A );
same( array( array(), null ), array( $asked, $step( $v, 'installer' )['territories'] ), 'the job has a salesperson: an administrator who opens it first does not ask' );
$v = $view( ALEX, $A );
$t = $step( $v, 'installer' )['territories'];
same( array( ROBIN, 'Covers 10001', array( SAM ), false ), array( $t['user_id'] ?? 0, $t['why'] ?? '', array_column( $t['others'] ?? array(), 'user_id' ), $t['can_open'] ?? null ), 'the salesperson is shown whom it names, why, who else could, and that Yes would be refused' );
same( array( '10001', 'project-' . $A, ALEX, array( 'Desk lamp', 'Fabric' ) ), array( $asked[0]['zip'], $asked[0]['key'], $asked[0]['seller_user_id'], array_column( $asked[0]['lines'], 'name' ) ), 'what it was asked' );
ok( ! preg_match( '/Exampleton|Sample St|111|555-0101/', json_encode( $asked ) ), 'never the customer, the street, or an amount', $asked );
$view( ALEX, $A );
$t = $step( $view( MORGAN, $A ), 'installer' )['territories'];
same( array( 1, ROBIN ), array( count( $asked ), $t['user_id'] ?? 0 ), 'one answer a job: kept, and shown to an administrator too' );
same( null, $step( $view( SAM, $A ), 'installer' )['territories'], 'not to whoever does the work' );
$set( ALEX, $A, 'installer', SAM );
same( array( array( 9, SAM, '', 0 ) ), $told, 'another person than the one named is reported too' );
$set( MORGAN, $A, 'installer', 0 );
$set( ALEX, $A, 'installer', SAM );
same( 1, count( $told ), 'once' );
same( 0, count( array_filter( array( $step( $view( ALEX, $A ), 'installer' )['territories'] ) ) ), 'and the question is gone' );
unset( $GLOBALS['options'][ ZJOB_Installer_Suggest::OPT ] );
$set( MORGAN, $A, 'installer', 0 );
$says = array( 'mode' => 'shadow' ) + $says;
same( null, $step( $view( ALEX, $A ), 'installer' )['territories'], 'a rule that is only being tried out changes nothing' );
same( null, ZJOB_Installer_Suggest::kept( $A ), 'and is not kept' );
$says = array( 'success' => true, 'mode' => 'live', 'user_id' => SAM, 'decision_id' => 12, 'why' => '', 'people' => array( array( 'user_id' => SAM, 'why' => 'Shades', 'labels' => array( 'Shades' ) ), array( 'user_id' => ROBIN, 'why' => 'Fabric', 'labels' => array( 'Fabric' ) ) ) );
$v = $view( ALEX, $A );
ok( isset( $step( $v, 'installer2' )['role'] ) && false !== strpos( $step( $v, 'installer2' )['label'], 'Fabric' ) && ROBIN === $step( $v, 'installer2' )['territories']['user_id'], 'work for two people is two steps, each with its part', $v );
unset( $GLOBALS['options'][ ZJOB_Installer_Suggest::OPT ] );
$says = array( 'success' => false );

/* ── Team Roles ─────────────────────────────────────────────────────────────────────────────────────────── */

section( 'What Team Roles knows' );
add_filter( 'zdz_abilities', static function ( $l ) { $l[] = array( 'key' => 'install.shades', 'label' => 'Install shades', 'job_role' => 'installer', 'retired' => false, 'roles' => array() ); return $l; } );
add_filter( 'zdz_people_who_can', static function ( $l, $key, $o ) { return 'install.shades' === $key ? array_merge( array( array( 'user_id' => ROBIN, 'name' => 'RE', 'level' => 'can' ) ), empty( $o['learning'] ) ? array() : array( array( 'user_id' => SAM, 'name' => 'SE', 'level' => 'learning' ) ) ) : $l; }, 10, 3 );
add_filter( 'zdz_register_capabilities', static function ( $caps ) {
	$caps['roles.who_can'] = array( 'callable' => static function ( $args ) { return array( 'success' => true, 'can' => array( array( 'id' => ROBIN, 'name' => 'RE' ) ), 'learning' => array( array( 'id' => SAM, 'name' => 'SE' ) ) ); }, 'descriptor' => array( 'verb' => 'roles.who_can', 'summary' => 'Who can', 'side_effect' => false, 'min_tier' => 'viewer' ) );
	return $caps;
} );
$r = $step( $view( ALEX, $A ), 'installer' );
same( array( true, array( ROBIN, 'can' ), array( SAM, 'learning' ) ), array( $r['used_roles'], array( $r['candidates'][0]['user_id'], $r['candidates'][0]['level'] ), array( $r['candidates'][1]['user_id'], $r['candidates'][1]['level'] ) ), 'who Can comes first, then who is Learning, and nobody is hidden' );

/* ── Teams ──────────────────────────────────────────────────────────────────────────────────────────────── */

section( 'Teams' );
$T    = 'ZJOB_Part_Teams';
$list = static function ( int $uid, string $view ) use ( $as ): array {
	return $as( $uid, static function () use ( $uid, $view ) { $r = whole_list( $uid, $view ); return array( $r['view'] ?? '', array_column( $r['rows'], 'id' ), $r['label'] ?? '' ); } );
};
same( array(), $as( MORGAN, static function () use ( $T ) { return $T::views( MORGAN ); } ), 'there is none until the business names one' );
$GLOBALS['options'][ $T::OPTION ] = array( array( 'label' => 'Shades', 'people' => array( ALEX, SAM ), 'can' => 'install.shades' ), array( 'label' => '', 'people' => array( SAM ) ), array( 'label' => 'Old crew', 'codes' => array( 'zq' ) ) );
same( array( array( 'shades', array( ALEX, SAM, ROBIN ) ), array( 'old_crew', array() ) ), $as( MORGAN, static function () use ( $T ) { return array_map( static function ( $t ) use ( $T ) { return array( $t['key'], $T::members( $t ) ); }, $T::all() ); } ), 'its people: chosen by name, and whoever Team Roles marks Can' );
same( array( $A ), $as( MORGAN, static function () use ( $T ) { return $T::ids_in( array( $T::all()[0] ) ); } ), 'the Projects its people started, wrote, made or hold a job of' );
$wpdb->update( 'wp_zest_estimates', array( 'reference' => 'Shades (ZQ)' ), array( 'id' => $eB ) );
same( array( $B ), $as( MORGAN, static function () use ( $T ) { return $T::ids_in( array( $T::all()[1] ) ); } ), 'and those that carry its initials' );
same( array( array( 'shades' ), array( 'shades', 'old_crew' ), array(), array() ), array_map( static function ( $u ) use ( $as, $T ) { return array_column( $as( $u, static function () use ( $T, $u ) { return $T::views( $u ); } ), 'key' ); }, array( SAM, MORGAN, BLAKE, DEVICE ) ), 'a view for its people, and for whoever reads every Project anyway' );
same( array( 'team-shades', array( $A ), 'Shades' ), $list( SAM, 'team-shades' ), 'the view shows its Projects' );
same( array( 'team-old_crew', array( $B ), 'Old crew' ), $list( MORGAN, 'team-old_crew' ), 'one an owner looks at' );
same( array(), $list( BLAKE, 'team-shades' )[1], 'nothing for somebody it is not offered to' );
same( array(), $list( ROBIN, 'team-shades' )[1], 'and being on a team opens no Project by itself' );
same( false, $as( ROBIN, static function () use ( $A ) { return Zjob_Project_Visibility::may_view_project( ROBIN, Zjob_Project::get( $A ) ); } ), 'nor by its address' );
$c = $step( $view( ALEX, $A ), 'installer' )['candidates'];
ok( in_array( 'Team: Shades', array_column( $c, 'why', 'user_id' )[ ROBIN ], true ), 'its people are suggested on its Projects', $c );
$GLOBALS['options'][ $T::SEE_OPTION ] = 1;
same( array( 'team-shades', array( $A ), 'Shades' ), $list( ROBIN, 'team-shades' ), 'once the business says so, a team reads its Projects' );
same( array( true, false, false ), $as( ROBIN, static function () use ( $A, $B ) { $p = Zjob_Project::get( $A ); return array( Zjob_Project_Visibility::may_view_project( ROBIN, $p ), Zjob_Project_Visibility::decide_money( ROBIN, $p ), Zjob_Project_Visibility::may_view_project( ROBIN, Zjob_Project::get( $B ) ) ); } ), 'the work, never the amounts, and no other team\'s' );
same( 'zjob_people_denied', is_wp_error( $r = $set( ROBIN, $A, 'installer', SAM ) ) ? $r->get_error_code() : 'saved', 'and never to act on it' );
$wpdb->fail = 'wp_zdz_jobs j';
same( array(), $as( ROBIN, static function () use ( $T ) { return $T::seen_ids( ROBIN ); } ), 'a list that could not be read gives nobody anything' );
$wpdb->fail = '';
unset( $GLOBALS['options'][ $T::SEE_OPTION ] );

/* ── Reaching the customer ──────────────────────────────────────────────────────────────────────────────── */

section( 'Call or email the customer' );
$gives = array( 'success' => true, 'email' => 'casey@example.com', 'phone' => '555-0101', 'first_name' => 'Casey', 'number' => '1001' );
$who   = array();
add_filter( 'zdz_register_capabilities', static function ( $caps ) use ( &$gives, &$who ) {
	$caps['estimate.contact_for'] = array( 'callable' => static function ( $args ) use ( &$gives, &$who ) { $who[] = $args['ref'] ?? ''; return $gives; }, 'descriptor' => array( 'verb' => 'estimate.contact_for', 'summary' => 'A contact', 'side_effect' => false, 'min_tier' => 'viewer' ) );
	return $caps;
} );
$reach = static function ( int $uid, string $pid ) use ( $as ) {
	return $as( $uid, static function () use ( $uid, $pid ) { return ZJOB_Projects_Ajax::detail_reply( $uid, $pid )['parts']['reach'] ?? null; } );
};
$r = $reach( ALEX, $A );
same( array( true, '555-0101', true, array( 'visit', 'question' ) ), array( $r['people'], $r['next']['phone'] ?? '', $r['next']['can_email'] ?? null, array_column( $r['next']['about'] ?? array(), 'key' ) ), 'sold and not booked: the salesperson calls, or writes about a day' );
ok( false === strpos( json_encode( $r ), '@' ), 'the address itself is never on the page', $r );
same( array( 'estimate:' . $eA ), array_unique( $who ), 'Estimates is asked, for the accepted estimate' );
$who = array();
$r   = $reach( SAM, $A );
same( array( true, null, array() ), array( $r['people'] ?? null, $r['next'] ?? null, $who ), 'whoever holds the job may ask, and nothing is asked before they do' );
$a = $post( 'zjob_customer_reach', SAM, array( 'project_id' => $A ) );
same( array( true, '555-0101' ), array( $a->ok, $a->data['phone'] ?? '' ), 'pressed: the phone' );
same( array( 404, 403, 403, 403, 403 ), array( $post( 'zjob_customer_reach', ROBIN, array( 'project_id' => $A ) )->code_, $post( 'zjob_customer_reach', JORDAN, array( 'project_id' => $A ) )->code_, $post( 'zjob_customer_reach', DEVICE, array( 'project_id' => $A ) )->code_, $post( 'zjob_customer_reach', VIEWER, array( 'project_id' => $A ) )->code_, $post( 'zjob_customer_reach', SAM, array( 'project_id' => $A ), 'bad' )->code_ ), 'somebody who cannot open it, one who may only read it, the shared device, Privacy View, a request without the nonce' );
$gives = array( 'success' => false, 'denied' => true );
$a = $post( 'zjob_customer_reach', SAM, array( 'project_id' => $A ) );
ok( 403 === $a->code_ && false !== strpos( $a->data['message'], 'Ask the salesperson' ), 'Estimates decides, and its no is said', $a->data );
$gives = array( 'success' => true, 'email' => 'casey@example.com', 'phone' => '', 'first_name' => 'Casey', 'number' => '1001' );
$GLOBALS['meta'][ ALEX ]['first_name'] = 'Alex';
$a = $post( 'zjob_contact_email', ALEX, array( 'project_id' => $A, 'about' => 'visit' ) );
ok( $a->ok && 'mailto' === $a->data['mode'] && 0 === strpos( $a->data['href'], 'mailto:casey%40example.com?subject=' ) && false !== strpos( $a->data['href'], '1001' ) && false !== strpos( $a->data['href'], 'Alex' ), 'without a mailbox here, a draft for the phone\'s own mail program', $a->data );
$drafts = array();
add_filter( 'zib_compose_handoff', static function ( $x, $uid, $d ) use ( &$drafts ) { $drafts[] = array( $uid, $d ); return array( 'token' => str_repeat( 'a1', 16 ) ); }, 10, 3 );
$a = $post( 'zjob_contact_email', ALEX, array( 'project_id' => $A, 'about' => 'question' ) );
same( array( 'inbox', str_repeat( 'a1', 16 ), ALEX, 'casey@example.com' ), array( $a->data['mode'], $a->data['token'], $drafts[0][0], $drafts[0][1]['to'] ), 'with one, a draft in their own mailbox' );
ok( false === strpos( json_encode( $a->data ), '@' ), 'and the page is told only its token', $a->data );
same( 409, $post( 'zjob_contact_email', ALEX, array( 'project_id' => $A, 'about' => 'order' ) )->code_, 'an order nobody placed is not written about' );
$oid = $as( ALEX, static function () use ( $A ) { return ZJOB_Project_Orders::create( $A, 'materials', array( 'units' => array(), 'parts' => array(), 'notes' => '' ), ALEX ); } );
$wpdb->update( ZJOB_Project_Orders::table(), array( 'status' => 'ordered' ), array( 'id' => $oid ) );
same( true, $post( 'zjob_contact_email', ALEX, array( 'project_id' => $A, 'about' => 'order' ) )->ok, 'once it is placed it is' );
$wpdb->update( 'wp_zdz_jobs', array( 'scheduled_start_utc' => '2026-11-02 15:00:00' ), array( 'id' => $jA ) );
same( null, $reach( ALEX, $A )['next'], 'once the work is on the calendar nothing stands beside the next step' );
$wpdb->update( 'wp_zdz_jobs', array( 'scheduled_start_utc' => null ), array( 'id' => $jA ) );
same( null, $reach( JORDAN, $B )['next'] ?? null, 'nor on a quote' );

/* ── Telling the people on it ───────────────────────────────────────────────────────────────────────────── */

section( 'Tell the people on it' );
$tell = static function ( int $uid, string $pid, string $text ) use ( $as ) { return $as( $uid, static function () use ( $uid, $pid, $text ) { return apply_filters( 'zdz_notes_tell_people', null, $uid, $pid, $text ); } ); };
same( false, apply_filters( 'zdz_notes_can_tell', false ), 'without Messages there is no tick' );
$sent = array();
add_filter( 'zim_dm_send', static function ( $x, $from, $to, $body ) use ( &$sent ) { $sent[] = array( $from, $to, $body ); return array( 'message_id' => 1 + count( $sent ) ); }, 10, 5 );
same( true, apply_filters( 'zdz_notes_can_tell', false ), 'with it there is' );
$set( ALEX, $A, 'installer', SAM );
$r = $tell( SAM, $A, 'The ladder is in the garage. Code 4471#' );
same( array( 'people' => 2, 'told' => 2, 'lately' => 0 ), $r, 'the people confirmed on it and whoever started it, never the writer' );
$got = array_column( $sent, 1 );
sort( $got );
same( array( array( ALEX, RILEY ), array( SAM ) ), array( $got, array_values( array_unique( array_column( $sent, 0 ) ) ) ), 'one message each, from the writer' );
same( array( 'people' => 2, 'told' => 0, 'lately' => 2 ), $tell( SAM, $A, 'And the keys' ), 'a second note minutes later does not ring twice' );
same( 2, count( $sent ), 'nothing more was sent' );
same( null, $tell( ROBIN, $A, 'x' ), 'somebody who cannot open the Project tells nobody' );
same( null, $tell( SAM, 'no-project', 'x' ), 'nor does a note on none' );

/* ── Drawings and notes on its photos ───────────────────────────────────────────────────────────────────── */

section( 'Who sees a drawing shared with this Project\'s people' );
$sees = static function ( int $uid, string $pid ) use ( $as ): bool { return $as( $uid, static function () use ( $uid, $pid ) { return (bool) apply_filters( 'zdz_media_layer_audience', false, $uid, 'project:' . $pid ); } ); };
same( array( true, true, false, false, false, false ), array( $sees( SAM, $A ), $sees( RILEY, $A ), $sees( MORGAN, $A ), $sees( ROBIN, $A ), $sees( DEVICE, $A ), $sees( VIEWER, $A ) ), 'the people confirmed on it who may still open it' );
$GLOBALS['options'][ ZJOB_Part_Marks::FOR_OPTION ] = 'open';
same( array( true, true, true, false, false, false ), array( $sees( SAM, $A ), $sees( RILEY, $A ), $sees( MORGAN, $A ), $sees( ROBIN, $A ), $sees( DEVICE, $A ), $sees( VIEWER, $A ) ), 'or, when the business says so, everybody who may open it' );
unset( $GLOBALS['options'][ ZJOB_Part_Marks::FOR_OPTION ] );
same( false, $as( SAM, static function () { return (bool) apply_filters( 'zdz_media_layer_audience', false, SAM, 'project:' ); } ), 'a context that names no Project is nobody\'s' );
$wpdb->query( "UPDATE wp_zdz_jobs SET assigned_user_id = " . ROBIN . " WHERE id = {$jA}" );
same( false, $sees( ROBIN, $A ), 'holding its job is not being confirmed on it' );
$wpdb->query( "UPDATE wp_zdz_jobs SET assigned_user_id = " . SAM . " WHERE id = {$jA}" );
same( array( 404, 403, 403 ), array( $post( 'zjob_photo_marks', ROBIN, array( 'project_id' => $A ) )->code_, $post( 'zjob_photo_marks', DEVICE, array( 'project_id' => $A ) )->code_, $post( 'zjob_photo_marks', VIEWER, array( 'project_id' => $A ) )->code_ ), 'the notes are read by whoever may open it' );

finish();
