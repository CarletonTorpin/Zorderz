<?php
/**
 * What the two screens are sent: an opened Project (and what a Privacy View account gets of it), a job's card; and the
 * two smaller rules that go with them: what a visit is for, and which estimate lines are not work.
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/photos-kit.php';
require_once $zjob . 'class-zjob-ajax.php';
require_once $zjob . 'class-zjob-schedule-context.php';
require_once $zdz_root . '/zorderz/inc/class-zdz-doc-conventions.php';
class ZDZ_Orchestrator { public static function point_agrees( $a, $m ) { return '' !== $m; } }

$A_AT = array( 40.0, -100.0 );
$AD   = '1 Sample Ln, Springfield, NY 10001';
place( $AD, $A_AT );
list( $eA, $A ) = quote( ALEX, 'Casey Exampleton', '1 Sample Ln', array( 'doc_number' => '1001' ) );
$j  = job( $eA, ALEX, SAM, 'Casey Exampleton', $AD, array( 'customer_business' => 'Example Co' ) );
$j2 = job( $eA, ALEX, ROBIN, 'Casey Exampleton', $AD );
ZJOB_Project_Locate::refresh( $A );
planner_says( array() );
$work  = photo( SAM, away( $A_AT, 4 ), '2026-10-10 10:00:00', array( 'title' => 'Casey Exampleton front, $450' ) );
$named = photo( SAM, null, '2026-10-10 10:00:00', array( 'privacy' => 'team', 'title' => 'x', 'description' => 'Casey Exampleton gate' ) );
$paper = photo( SAM, away( $A_AT, 4 ), '2026-10-10 10:00:00', array( 'privacy' => 'team', 'media_type' => 'document', 'filename' => 'plan.pdf', 'title' => 'Exampleton plan' ) );
$fin   = photo( SAM, null );
$wpdb->insert( ZJOB_Media::table(), array( 'job_id' => $j, 'media_id' => $fin, 'role' => 'finish', 'match_method' => 'finish', 'confidence' => 'confirmed', 'added_by' => SAM, 'added_at' => '2026-10-10 11:00:00' ) );
$wpdb->insert( ZJOB_Media::table(), array( 'job_id' => $j, 'media_id' => $work, 'match_method' => 'geo', 'confidence' => 'suggested', 'added_at' => '2026-10-10 11:00:00' ) );

$open = static function ( int $uid ) use ( $A ): ?array {
	$GLOBALS['me'] = $uid;
	flush_all();
	$r             = ZJOB_Projects_Ajax::detail_reply( $uid, $A );
	$GLOBALS['me'] = 0;
	return $r;
};

section( 'An opened Project' );
$d = $open( SAM );
ok( isset( $d['media'] ) && array( $fin ) === ids( $d['media']['record'] ) && in_array( $work, ids( $d['media']['near'] ), true ) && array( $named ) === ids( $d['media']['named'] ) && array( $paper ) === ids( $d['media']['docs'] ), 'its photos and documents come with it', $d['media'] ?? null );
ok( array( array( 'id' => $j, 'label' => 'Service' ) ) === $d['media']['camera_jobs'], 'and the one job this person may take photos from', $d['media']['camera_jobs'] );
ok( abs( 40.0 - $d['project']['map']['lat'] ) < 1e-6, 'the point of its house, for the map link' );
$it = array_column( $d['media']['near']['items'], null, 'media_id' )[ $work ];
ok( false === strpos( $it['title'], '450' ) && 'photo' === $it['type'], 'an amount in a photo\'s title is left out', $it );
same( null, $open( BLAKE ), 'somebody who may not open it gets nothing' );
$d = $open( ALEX );
ok( true === $d['media']['linked']['can_link'], 'who may act on it may add photos' );

$pick = photo( SAM, null, '2026-10-10 10:00:00', array( 'meta' => array( 'for' => array( 'app' => 'route-planner', 'kind' => 'trailer_end' ) ) ) );
$wpdb->insert( ZJOB_Media::table(), array( 'job_id' => $j, 'media_id' => $pick, 'match_method' => 'manual', 'confidence' => 'confirmed', 'added_by' => SAM, 'added_at' => '2026-10-10 11:00:00' ) );
flush_all();
$r = Zjob_Project_Resolver::src_record( SAM, Zjob_Project::get( $A ), false );
ok( array( $fin ) === array_column( $r['data']['photos'], 'media_id' ) && 1 === $r['data']['photo_count'] && ! $r['data']['strip_is_short'], 'its record counts what this person is shown, not a photo held back', $r['data'] );
$wpdb->delete( ZJOB_Media::table(), array( 'media_id' => $pick ) );

section( 'The same Project for a Privacy View account' );
$untok  = photo( SAM, away( $A_AT, 5 ), '2026-10-10 10:00:00', array( 'share_token' => '' ) );
$before = stored();
$d      = $open( VIEWER );
$text   = json_encode( $d );
ok( is_array( $d ) && $d['media']['near']['items'], 'it sees that there are photos' );
foreach ( array( 'Exampleton', 'Casey', 'Sample Ln', 'Example Co', 'Sam Example', 'Robin Example', 'plan', 'raw-', '40.0', '"lat"', '1001' ) as $bad ) {
	ok( false === strpos( $text, $bad ), 'nothing in the reply says "' . $bad . '"', substr( $text, max( 0, (int) strpos( $text, $bad ) - 80 ), 200 ) );
}
ok( null === $d['project']['map'] && array() === $d['media']['camera_jobs'] && false === $d['media']['linked']['can_link'], 'no point, no camera, nothing to change' );
ok( false === strpos( $text, '"can_link":true' ) && false === strpos( $text, '"can_add":true' ) && false === strpos( $text, '"can_unlink":true' ), 'every "may" is no' );
ok( false === strpos( $text, 'zprj_g' ), 'and no grant' );
same( '', array_column( $d['media']['near']['items'], null, 'media_id' )[ $untok ]['url'], 'a photo nobody has opened yet has no address for it' );
same( $before, stored(), 'looking writes nothing' );

section( 'A job\'s card' );
$a = ask( array( 'ZJOB_AJAX', 'list_jobs' ), SAM, array( 'bucket' => '' ) );
$c = array_column( $a->data['jobs'], null, 'id' )[ $j ];
same( array( 1, 1, true, true ), array( $c['photos'], $c['photos_ask'], $c['photos_open'], $c['can_photo'] ), 'its photos, those to check, and what this person may do' );
ok( abs( 40.0 - $c['map']['lat'] ) < 1e-6, 'and the point of the house' );

section( 'A logged repair, which has neither a job nor an estimate' );
$R_AT = array( 40.02, -100.02 );
$R_AD = '12 Sample Ct, Springfield';
place( $R_AD, $R_AT );
$R = Zjob_Project::ensure( array( 'origin_system' => 'repair', 'origin_id' => 'r41-1', 'created_by' => RILEY, 'customer' => array( 'name' => 'Riley <i>Sampleford</i>', 'address' => $R_AD ) ) );
$wpdb->insert( ZJOB_Repair_Log::table(), array( 'project_id' => $R, 'user_id' => RILEY, 'street' => $R_AD, 'created_at' => '2026-10-09 09:00:00' ) );
$wpdb->update( 'wp_zdz_work_items', array( 'created_at' => '2026-10-09 09:00:00' ), array( 'id' => $R ) );
$mine  = photo( RILEY, away( $R_AT, 4 ) );
$other = photo( ROBIN, away( $R_AT, 4 ) );
flush_all();
same( array( 'name' => 'Riley <i>Sampleford</i>', 'business' => '', 'address' => $R_AD ), Zjob_Project::customer_facts( $R ), 'who and where are what was said when it was logged' );
same( 'Riley &lt;i&gt;Sampleford&lt;/i&gt;', Zjob_Project::customer_block( $R )['name'], 'and a screen gets it escaped' );
ok( abs( 40.02 - (float) ZJOB_Project_Locate::place( $R )['lat'] ) < 1e-6, 'so it has a place on the map' );
$see = static function ( int $uid ) use ( $R ): ?array {
	$GLOBALS['me'] = $uid;
	flush_all();
	$r             = ZJOB_Projects_Ajax::detail_reply( $uid, $R );
	$GLOBALS['me'] = 0;
	return $r;
};
$d   = $see( RILEY );
$all = array_merge( ids( $d['media']['record'] ), ids( $d['media']['near'] ), ids( $d['media']['named'] ) );
ok( in_array( $mine, $all, true ) && ! in_array( $other, $all, true ), 'whoever logged it sees their own photos of that house, never a colleague\'s private one', $all );
$text = json_encode( $see( VIEWER ) );
ok( false === strpos( $text, 'Sampleford' ) && false === strpos( $text, 'Sample Ct' ) && false === strpos( $text, '40.02' ), 'a Privacy View account gets neither the name nor the street', $text );

section( 'What a visit is for' );
flush_all();
same( 'install', Zjob_Schedule_Context::kind_for_project( $A ), 'work under way: to do it' );
list( $eQ, $Q ) = quote( ALEX, 'Riley Sampleford', '3 Sample Ln', array( 'doc_number' => '1002' ) );
$k = Zjob_Schedule_Context::kind_for_project( $Q );
same( 'visit', $k, 'only a quote: to look at it' );
same( '', Zjob_Schedule_Context::kind_for_project( 'nothing' ), 'no such Project' );
$b = Zjob_Schedule_Context::compose( array(), array( 'ns' => 'project', 'ref_id' => $Q, 'actor' => ALEX ) );
ok( 'visit' === $b['prefill']['kind'] && 'Riley Sampleford' === $b['prefill']['title'] && '3 Sample Ln, Springfield, NY 10001' === $b['prefill']['location'] && $Q === $b['origin']['ref_id'], 'a quote with no job is filled in from its estimate', $b );
same( array(), Zjob_Schedule_Context::compose( array(), array( 'ns' => 'project', 'ref_id' => $Q, 'actor' => BLAKE ) ), 'and nothing is said to someone who may not act on it' );

section( 'The Projects list names a quote and a logged repair too' );
$list = static function ( int $uid ): string {
	$GLOBALS['me'] = $uid;
	flush_all();
	$r             = json_encode( whole_list( $uid ), JSON_UNESCAPED_SLASHES );
	$GLOBALS['me'] = 0;
	return $r;
};
$text = $list( MORGAN );
ok( false !== strpos( $text, '3 Sample Ln, Springfield' ) && false !== strpos( $text, '12 Sample Ct, Springfield' ) && false !== strpos( $text, 'Sampleford' ), 'for whoever may see them', $text );
$text = $list( VIEWER );
ok( 3 === substr_count( $text, '"customer":' ), 'a Privacy View account sees that they are there', $text );
foreach ( array( 'Sampleford', 'Exampleton', 'Sample Ln', 'Sample Ct', 'Example Co' ) as $bad ) {
	ok( false === strpos( $text, $bad ), 'and is not told "' . $bad . '"', $text );
}

section( 'An estimate\'s lines that are not work' );
$is = array( 'ZJOB_AJAX', 'is_bookkeeping_line' );
ok( $is( 'Location: 1 Sample Ln' ) && $is( 'Property location', array( 'unit_price' => '0.00' ) ) && $is( ' LOCATION ', array( 'rate' => 0 ) ), 'where the work is, at no price' );
ok( ! $is( 'Location survey', array( 'unit_price' => 80 ) ) && ! $is( 'Locations of units' ) && ! $is( 'Service call' ), 'a line with a price is work, and so is another word' );
add_filter( 'zjob_bookkeeping_lines', static function ( $l ) {
	$l[] = 'tax included';
	return $l;
} );
ok( $is( 'Tax included in the price' ), 'a business adds its own' );
ok( ! $is( 'Repair, no charge' ) && ! $is( 'Fitting included' ), 'free work is work' );
$GLOBALS['options'][ ZDZ_Doc_Conventions::OPTION ] = array( 'estimate' => array( 'leading' => array( array( 'description' => 'Site', 'description_synonyms' => array( 'Site address' ) ) ), 'trailing' => array( array( 'text' => 'Fitting included' ) ) ) );
ZDZ_Doc_Conventions::flush();
ok( $is( 'Site: the rear yard' ) && $is( 'Fitting included' ) && ! $is( 'Fitting included', array( 'price' => 40 ) ), 'the lines a business puts first and last on every estimate are not, unless they have a price' );
$a = ask( array( 'ZJOB_AJAX', 'create_from_estimate' ), ALEX, array( 'estimate_id' => $eA, 'assigned_user_id' => SAM, 'lines_json' => json_encode( array( array( 'description' => 'Location: 1 Sample Ln', 'price' => 0 ) ) ) ) );
ok( ! $a->ok && 'not_job_lines' === ( $a->data['message'] ?? '' ) && 400 === $a->code_, 'and none of them can be sent as a job', array( $a->ok, $a->data, $a->code_ ) );

section( 'A job made from an estimate takes its customer along' );
class ZEST_Access { public static function may_open( $row, $uid ) { return ALEX === (int) $uid; } }
$wpdb->update( 'wp_zest_estimates', array( 'customer_org' => 'Sample Shop', 'customer_phone' => '555-0100' ), array( 'id' => $eA ) );
$line = array( 'estimate_id' => $eA, 'assigned_user_id' => SAM, 'customer_name' => 'Casey Exampleton', 'lines_json' => json_encode( array( array( 'description' => 'Fit a shelf', 'quantity' => 1 ) ) ) );
$made = static function ( $a ): array { return (array) ZJOB_Jobs::get( (int) ( $a->data['results'][0]['id'] ?? 0 ) ); };
$j    = $made( ask( array( 'ZJOB_AJAX', 'create_from_estimate' ), ALEX, $line ) );
$e    = $wpdb->get_row( 'SELECT * FROM wp_zest_estimates WHERE id = ' . (int) $eA, ARRAY_A );
same( array( $e['customer_street'] . ', Springfield, NY 10001', '555-0100', 'Sample Shop' ), array( $j['customer_address'] ?? '', $j['customer_phone'] ?? '', $j['customer_business'] ?? '' ), 'the crew has the address and the phone, with no CRM' );
$j = $made( ask( array( 'ZJOB_AJAX', 'create_from_estimate' ), ALEX, array( 'customer_address' => '9 Other St', 'customer_phone' => '555-0199' ) + $line ) );
same( array( '9 Other St', '555-0199' ), array( $j['customer_address'] ?? '', $j['customer_phone'] ?? '' ), 'what was said stays as it was said' );
$j = $made( ask( array( 'ZJOB_AJAX', 'create_from_estimate' ), MORGAN, $line ) );
same( array( '', '' ), array( $j['customer_address'] ?? '', $j['customer_phone'] ?? '' ), 'an estimate the person may not open says nothing' );

finish();
