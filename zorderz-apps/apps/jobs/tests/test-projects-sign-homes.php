<?php
/**
 * Homes where finished work could carry a yard sign (ZJOB_Sign_Homes): which homes, for whom, and with what words; how
 * much finished work stands near a corner; and the homeowner's answer kept on the Project. Asked through the platform's
 * own registry, with its own address cache and its own rule for a point that agrees with the address.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-projects-sign-homes.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/projects-kit.php';
foreach ( array( 'capabilities', 'orchestrator' ) as $c ) {
	require_once dirname( __DIR__, 4 ) . '/zorderz/inc/class-zdz-' . $c . '.php';
}
foreach ( array( 'my-counts', 'installed-counts', 'notes', 'notify', 'sealed', 'accept-notice', 'marketing', 'project-orders', 'ask-finished', 'pack', 'sign-homes' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/class-zjob-' . $f . '.php';
}
class ZDZ_Maps { public static $last = false; public static function number_last() { return self::$last; } }
$S = 'ZJOB_Sign_Homes';
$S::init();
$GLOBALS['dms'] = array();
add_filter( 'zim_dm_send', static function ( $r, $from, $to, $body ) { $GLOBALS['dms'][] = array( $from, $to, $body ); return array( 'message_id' => count( $GLOBALS['dms'] ) ); }, 10, 4 );

// Noon in New York on Friday 11 December 2026. 180 days back is 14 June, whose midnight there is 04:00 UTC.
$S::$now = ( new DateTimeImmutable( '2026-12-11 12:00:00', new DateTimeZone( 'America/New_York' ) ) )->getTimestamp();
$C       = array( 42.5, -73.5 );
$n       = 0;
$geo     = static function ( string $address, array $at, ?string $words = null, string $by = 'networked' ) use ( $wpdb ): void {
	place( $address, $at, null === $words ? strtoupper( $address ) : $words );
	$wpdb->update( 'wp_zdz_places', array( 'provider' => $by, 'matched_address' => null === $words ? strtoupper( $address ) : $words ), array( 'addr_hash' => ZDZ_Geocoder::hash( $address ) ) );
};
/** A Project with one finished job, its house $north metres from the middle: its id. */
$home = static function ( string $done, float $north, array $o = array() ) use ( &$n, $C, $geo ): string {
	$n++;
	$by   = $o['by'] ?? ALEX;
	$addr = $o['address'] ?? ( 100 + $n ) . ' Example Ave, Springfield, NY 10001';
	list( $e, $pid ) = quote( $by, $o['name'] ?? 'Quinn Exampleton', strtok( $addr, ',' ) );
	job( $e, $by, $o['worker'] ?? SAM, $o['name'] ?? 'Quinn Exampleton', $addr, ( $o['job'] ?? array() ) + array( 'status' => 'done', 'worker_done_at' => $done, 'updated_at' => $done ) );
	if ( empty( $o['nowhere'] ) ) {
		$geo( $addr, away( $C, $north ), $o['words'] ?? null, $o['geocoder'] ?? 'networked' );
	}
	ZJOB_Project_Locate::refresh( $pid );
	return $pid;
};
$as = static function ( int $uid, callable $f ) {
	$was           = $GLOBALS['me'];
	$GLOBALS['me'] = $uid;
	flush_all();
	$r             = $f();
	$GLOBALS['me'] = $was;
	return $r;
};
$pins = array_map( static function ( $i ) use ( $C ) { list( $la, $ln ) = away( $C, 500.0 * $i ); return array( 'lat' => $la, 'lng' => $ln ); }, range( 0, 7 ) ); // everything from 0 to 3,900 m north
$ask  = static function ( int $uid, array $more = array() ) use ( $as, $pins ): array { return $as( $uid, static function () use ( $more, $pins ) { return ZDZ_Capabilities::invoke( 'jobs.sign_homes', $more + array( 'mode' => 'homes', 'points' => $pins, 'm' => 400 ) ); } ); };
$who  = static function ( array $r ): array { return array_column( $r['homes'] ?? array(), 'project_id' ); };
$num  = static function ( int $uid, array $pts ) use ( $as ) { return $as( $uid, static function () use ( $pts ) { return apply_filters( 'zjob_sign_home_counts', null, array( 'points' => $pts ) ); } ); };
$said = static function ( int $uid, $pid, $ans, array $more = array() ) use ( $as ) { return $as( $uid, static function () use ( $uid, $pid, $ans, $more ) { return apply_filters( 'zjob_sign_home_answer', null, $more + array( 'project_id' => $pid, 'answer' => $ans, 'user_id' => $uid ) ); } ); };

section( 'What it is' );
$c = ZDZ_Capabilities::get( 'jobs.sign_homes' );
same( array( false, 'viewer', false, false, false, 'jobs' ), array( $c['side_effect'], $c['tier'], $c['kiosk'], $c['kiosk_bounded'], $c['needs_app'], $c['app'] ), 'a read, for anybody who works here, never the shared device; Jobs is not needed for it' );
ok( ! array_filter( array_keys( ZDZ_Capabilities::all() ), static function ( $v ) { return false !== strpos( $v, 'count' ) && 0 === strpos( $v, 'jobs.sign' ); } ), 'the counts are no verb' );

section( 'Which homes' );
$A  = $home( '2026-12-01 18:00:00', 100 );
$B  = $home( '2026-06-14 04:00:00', 200 );                                                  // midnight in New York, the first day
$out = array(
	'finished a minute before the window' => $home( '2026-06-14 03:59:00', 300 ),
	'nowhere on the map'                  => $home( '2026-12-02 18:00:00', 0, array( 'nowhere' => true ) ),
	'far from every point'                => $home( '2026-12-02 18:00:00', 9000 ),
	'another house\'s point'              => $home( '2026-12-02 18:00:00', 500, array( 'address' => '41 Sample Ln, Springfield, NY 10001', 'words' => '9 SAMPLE LN, SPRINGFIELD, NY, 10001' ) ),
	'another town\'s'                     => $home( '2026-12-02 18:00:00', 510, array( 'address' => '43 Sample Ln, Springfield, NY 10001', 'words' => '43 SAMPLE LN, NORTHTOWN, NY, 10999' ) ),
	'a point nobody can check'            => $home( '2026-12-02 18:00:00', 520, array( 'address' => '45 Sample Ln, Springfield, NY 10001', 'words' => '' ) ),
	'a test'                              => $home( '2026-12-02 18:00:00', 530, array( 'name' => 'Test Customer' ) ),
	'waiting to close'                    => $home( '2026-12-02 18:00:00', 540, array( 'job' => array( 'status' => 'pending_close' ) ) ),
	'called off'                          => $home( '2026-12-02 18:00:00', 550, array( 'job' => array( 'status' => 'cancelled' ) ) ),
	'finished in May, only edited since'  => $home( '2026-05-01 18:00:00', 560, array( 'job' => array( 'updated_at' => '2026-12-05 18:00:00' ) ) ),
);
$open = $home( '2026-12-02 18:00:00', 570 );
job( (int) Zdz_Flow_Refs::ids( $open, 'estimate', 'document' )[0], ALEX, SAM, 'Quinn Exampleton', '', array( 'status' => 'open' ) );
$out['with work still to do'] = $open;
$gone = $home( '2026-12-02 18:00:00', 580 );
$GLOBALS['options'][ ZJOB_Jobs::CLEARED_OPT ] = array( (int) Zjob_Project::jobs_for( $gone )[0]['id'] );
$out['whose only job was a test somebody cleared'] = $gone;
$D = $home( '2026-05-20 18:00:00', 600, array( 'job' => array( 'closed_at' => '2026-12-04 03:00:00' ) ) );  // done in May, closed on the evening of the 3rd in New York
$E = $home( '2026-11-26 18:00:00', 700 );
job( (int) Zdz_Flow_Refs::ids( $E, 'estimate', 'document' )[0], ALEX, SAM, 'Quinn Exampleton', '', array( 'status' => 'cancelled', 'updated_at' => '2026-12-08 18:00:00' ) );
$J = $home( '2026-11-17 18:00:00', 800, array( 'by' => JORDAN, 'worker' => ROBIN ) );
// two Projects of one home: the client is known, and the street is one
$H1 = $home( '2026-10-01 18:00:00', 900, array( 'address' => '77 Example Rd, Springfield, NY 10001', 'job' => array( 'crm_contact_id' => 9 ) ) );
$H2 = $home( '2026-11-20 18:00:00', 900, array( 'address' => '77 Example Rd, Springfield, NY 10001', 'job' => array( 'crm_contact_id' => 9 ) ) );
// the Project's own address is not on the map; of its jobs' two others, the newer one's is taken
$K  = $home( '2026-11-22 18:00:00', 0, array( 'address' => '9 Sample Rd, Springfield, NY 10001', 'nowhere' => true ) );
$ke = (int) Zdz_Flow_Refs::ids( $K, 'estimate', 'document' )[0];
foreach ( array( '9 Sample Rd Rear, Springfield, NY 10001' => 9000, '9 Sample Rd Front, Springfield, NY 10001' => 1000 ) as $a => $north ) {
	job( $ke, ALEX, SAM, 'Quinn Exampleton', $a, array( 'status' => 'done', 'worker_done_at' => '2026-11-22 18:00:00' ) );
	$geo( $a, away( $C, $north ) );
}
$r = $ask( ALEX );
same( array( true, 'homes', 180, 400, false ), array( $r['success'], $r['mode'], $r['days'], $r['m'], $r['cut'] ), 'answered' );
same( array( $D, $A, $E, $K, $H2, $J, $B ), $who( $r ), 'the finished ones, by the day they finished, the newest first' );
foreach ( $out as $why => $pid ) {
	ok( ! in_array( $pid, $who( $r ), true ), 'never one ' . $why );
}
$by = array_column( $r['homes'], null, 'project_id' );
same( array( 'key' => 'p:' . $A, 'project_id' => $A, 'home' => 'p:' . $A, 'lat' => round( away( $C, 100 )[0], 6 ), 'lng' => -73.5, 'street' => 'Example Ave', 'finished' => '2026-12-01' ), $by[ $A ], 'a home is its Project, its point, its street and its day, and nothing else' );
same( array( '2026-12-03', '2026-06-14' ), array( $by[ $D ]['finished'], $by[ $B ]['finished'] ), 'the later of done and closed, on the business\'s calendar' );
ok( 1 === preg_match( '/\Ah:[0-9a-f]{32}\z/', $by[ $H2 ]['home'] ) && ! isset( $by[ $H1 ] ), 'two Projects of one home are one home, by the newest', $by[ $H2 ] );
same( round( away( $C, 1000 )[0], 6 ), $by[ $K ]['lat'], 'an address that is not on the map gives way to its newest job\'s' );
$said_all = (string) preg_replace( '/\b[0-9A-Z]{26}\b|\b[0-9a-f]{32}\b/', 'id', (string) json_encode( $r ) ); // an id is made by chance, and may hold any three letters
ok( ! preg_match( '/Quinn|Exampleton|Springfield|10001|PRJ|\b1\d\d Example/', $said_all ), 'no name, no town, no code, no house number', $r );
same( array( $D, $A, $E, $K, $H2, $B ), $who( $ask( SAM ) ), 'who works in the field gets the ones they may open' );
same( array( $J ), $who( $ask( ROBIN ) ), 'each their own' );
same( array( true, array() ), array( $ask( BLAKE )['success'], $who( $ask( BLAKE ) ) ), 'and who was on none of them gets none, which is an answer' );
on_step( $A, 'installer2', BLAKE );
same( array( $A ), $who( $ask( BLAKE ) ), 'until the Project names them on one of its steps' );
$wpdb->query( 'DELETE FROM wp_zjob_project_people' );
same( array( $D, $A, $E, $K, $H2, $J, $B ), $who( $ask( MORGAN ) ), 'an owner gets all of them, a test never' );
same( array( $A ), $who( $ask( ALEX, array( 'points' => array( away( $C, 100 ) ), 'm' => 50 ) ) ), 'only within the circle, and a point may be a pair' );
$GLOBALS['options']['zjob_sign_homes'] = array( 'days' => 9 );
same( array( 9, array( $D ) ), array( $ask( ALEX )['days'], $who( $ask( ALEX ) ) ), 'a business that says nine days gets nine' );
unset( $GLOBALS['options']['zjob_sign_homes'] );
$GLOBALS['options'][ ZJOB_Project_PV_Test::OPT_READY ] = 2;
$wpdb->insert( ZJOB_Project_PV_Test::table(), array( 'project_id' => $E, 'account_id' => VIEWER, 'how' => ZJOB_Project_PV_Test::MARKED, 'made_by' => MORGAN ) );
ok( ! in_array( $E, $who( $ask( MORGAN ) ), true ), 'one marked as a test a moment ago is out for everybody, an owner too' );
$wpdb->query( 'DELETE FROM wp_zjob_project_tests' );
flush_all();

section( 'Before the index lists them' );
$kept = $wpdb->get_results( 'SELECT * FROM wp_zjob_project_places', ARRAY_A );
$wpdb->query( 'DELETE FROM wp_zjob_project_places' );
same( $r, $ask( ALEX ), 'the answer is the same, worked out from the jobs' );
$GLOBALS['options'][ ZJOB_Project_Locate::OPT_READY ] = 0;
same( $r, $ask( ALEX ), 'and with no index at all' );
$GLOBALS['options'][ ZJOB_Project_Locate::OPT_READY ] = 1;
foreach ( $kept as $row ) {
	$wpdb->insert( 'wp_zjob_project_places', $row );
}

section( 'A question that is not one' );
foreach ( array(
	'no mode'               => array( 'mode' => '' ),
	'the counts'            => array( 'mode' => 'counts' ),
	'no points'             => array( 'points' => array() ),
	'points that are words' => array( 'points' => 'here' ),
	'half a point'          => array( 'points' => array( array( 'lat' => 1 ) ) ),
	'a point off the map'   => array( 'points' => array( array( 91, 0 ) ) ),
	'twenty-five points'    => array( 'points' => array_fill( 0, 25, $C ) ),
	'no distance'           => array( 'm' => 0 ),
	'too wide a circle'     => array( 'm' => 401 ),
	'a list for a distance' => array( 'm' => array( 5 ) ),
) as $why => $q ) {
	$x = $ask( ALEX, $q );
	ok( false === $x['success'] && '' !== $x['error'] && ! isset( $x['homes'] ) && ! isset( $x['counts'] ), $why . ' is said, never answered with none', $x );
}

section( 'Who may ask' );
foreach ( array( DEVICE => 'the shared device', VIEWER => 'an account in Privacy View', 0 => 'nobody' ) as $uid => $what ) {
	ok( ! empty( $ask( $uid )['denied'] ) && ! isset( $ask( $uid )['homes'] ), 'not ' . $what );
	ok( ! empty( $num( $uid, array( $C ) )['denied'] ) && ! isset( $num( $uid, array( $C ) )['counts'] ), 'nor for the counts' );
}
ok( ! empty( ZJOB_Sign_Homes::from_capability( array( 'user_id' => ALEX, 'is_kiosk' => true, 'mode' => 'homes', 'points' => $pins, 'm' => 400 ) )['denied'] ), 'and not where the registry says it is a shared device' );
$GLOBALS['temp'] = array( 'zjob_sign_homes_' . SAM . '_20261211' => 299 );
ok( $ask( SAM )['success'] && ! $ask( SAM )['success'] && ! $num( SAM, array( $C ) )['success'], 'three hundred questions a day, homes and counts together' );
ok( $ask( ALEX )['success'], 'each person their own' );
$GLOBALS['temp'] = array();

section( 'How much finished work stands near a corner' );
$at   = static function ( float $north, float $east = 0.0 ) use ( $C ) { return away( $C, $north, $east ); };
$mid  = static function ( array $p ): array { return ZJOB_Sign_Homes::cell_of( $p[0], $p[1] ); };
$lone = $home( '2026-12-05 18:00:00', 30000 );
$spot = $at( 30000 );
$cell = $mid( $spot );
$near = $num( ALEX, array( $cell, $spot, away( $cell, 390 ), away( $cell, 410 ) ) )['counts'];
same( array( 1, 1, 1, 0 ), $near, 'a home is counted from the middle of its square' );
$inside = array();
foreach ( array( array( 0, 0 ), array( 150, 0 ), array( -150, 120 ), array( 60, -170 ) ) as $d ) {
	$inside[] = $mid( away( $cell, $d[0], $d[1] ) );
}
same( 1, count( array_unique( array_map( 'json_encode', $inside ) ) ), 'so wherever it stands in that square, every question gets the same answer' );
ok( ZJOB_Project_Locate::dist_m( $cell[0], $cell[1], $spot[0], $spot[1] ) < 283.0, 'the square is 400 m on a side' );
$home( '2026-12-06 18:00:00', 30000, array( 'by' => JORDAN, 'worker' => ROBIN ) );
$home( '2026-12-06 18:00:00', 30000, array( 'name' => 'Test Customer' ) );
same( array( 'success' => true, 'counts' => array( 2, 0 ), 'radius_m' => 400, 'days' => 90 ), $num( BLAKE, array( $cell, $at( 60000 ) ) ), 'a number for each point, whoever may open those Projects, a test never; numbers and nothing else' );
$two = $num( ALEX, array( $mid( $at( 900 ) ) ) )['counts'][0];
$wpdb->update( 'wp_zdz_jobs', array( 'crm_contact_id' => 0 ), array( 'crm_contact_id' => 9 ) );
ZJOB_Project_Locate::refresh( $H1 );
ZJOB_Project_Locate::refresh( $H2 );
same( $two + 1, $num( ALEX, array( $mid( $at( 900 ) ) ) )['counts'][0], 'a home with two finished Projects was counted once; two homes are two' );
$old = $home( '2026-09-01 18:00:00', 40000 );
same( array( 0 ), $num( ALEX, array( $mid( $at( 40000 ) ) ) )['counts'], 'work finished longer ago is not counted' );
add_filter( 'zjob_sign_home_rules', static function ( $r ) { return array( 'near_days' => 120, 'near_m' => 50 ) + $r; } );
$x = $num( ALEX, array( $mid( $at( 40000 ) ) ) );
same( array( array( 1 ), 200, 120 ), array( $x['counts'], $x['radius_m'], $x['days'] ), 'until the business counts further back; and never a circle smaller than half a square' );
remove_all_filters( 'zjob_sign_home_rules' );
same( array(), $num( ALEX, array() )['counts'], 'no points, no numbers' );
ok( ! $num( ALEX, array_fill( 0, 61, $C ) )['success'] && ! $num( ALEX, array( array( 'x' ) ) )['success'], 'more than sixty points, or one that is none, is said' );
same( 'theirs', $as( ALEX, static function () { return ZJOB_Sign_Homes::counts_filter( 'theirs', array() ); } ), 'an answer somebody gave already is left alone' );

section( 'What could not be read is never none' );
foreach ( array( 'worker_done_at >=' => 'the jobs', 'wp_zdz_work_item_refs' => 'what the Projects hold', 'FROM wp_zdz_work_items' => 'the Projects', 'wp_zjob_project_places' => 'where they are', 'wp_zdz_places' => 'the address cache', 'wp_zjob_project_people' => 'who is on them' ) as $sql => $what ) {
	$wpdb->fail = $sql;
	$x = $ask( ALEX );
	$y = $num( ALEX, array( $C ) );
	$wpdb->fail = '';
	ok( false === $x['success'] && ! isset( $x['homes'] ) && false === $y['success'] && ! isset( $y['counts'] ), $what, array( $x, $y ) );
}
$GLOBALS['options'][ ZDZ_Geocoder::SCHEMA_OPTION ] = 0;
ok( false === $ask( ALEX )['success'], 'a site whose address cache is not set up yet says so too' );
$GLOBALS['options'][ ZDZ_Geocoder::SCHEMA_OPTION ] = ZDZ_Geocoder::SCHEMA_VERSION;

section( 'The street' );
foreach ( array(
	'1012 EXAMPLE AVE, SPRINGFIELD, NY, 10001'        => 'Example Ave',
	'12 VIEW POINT DR, SPRINGFIELD, NY'               => 'View Point Dr',
	'100 US HIGHWAY 20, SPRINGFIELD, NY'             => 'US Highway 20',
	'7 4TH ST, SPRINGFIELD, NY'                       => '4th St',
	'9 1/2 NE SAMPLE RD, SPRINGFIELD, NY'             => 'NE Sample Rd',
	"15 O'EXAMPLE ST, SPRINGFIELD, NY"                => "O'Example St",
	'15 MCSAMPLE ST, SPRINGFIELD, NY'                 => 'McSample St',
	'12-14 EXAMPLE AVE UNIT 7, SPRINGFIELD, NY'       => 'Example Ave',
	'12 EXAMPLE AVE # 7, SPRINGFIELD, NY'             => 'Example Ave',
	'12 Example Ave - Quinn Exampleton, Springfield'  => 'Example Ave',
	'12 Example Ave c/o Quinn Exampleton, Springfield' => 'Example Ave',
	'12 Example Ave (Quinn Exampleton), Springfield'  => 'Example Ave',
	'12 Example Ave; Quinn Exampleton, Springfield'   => 'Example Ave',
	'12, Rue de l\'Exemple, Exempleville'             => 'Rue de l\'Exemple',
	'Example Hall, 12, Sample Street, Springfield'    => 'Sample Street',
	'Example Hall, 12 Sample Street, Springfield'     => 'Sample Street',
	'12 ÉXEMPLE ST, SPRINGFIELD, NY'                  => 'Éxemple St',
	'EXAMPLE AVE, SPRINGFIELD, NY, 10001'             => '',
	'12 EXAMPLE AVE SPRINGFIELD NY 10001'             => '',
	'12 EXAMPLE AVE SPRINGFIELD 10001, NY'            => '',
	'12 ONE TWO THREE FOUR FIVE SIX ST, SPRINGFIELD'  => '',
	'12, 10001, Springfield'                          => '',
	'Musterstraße 12, 12345 Musterstadt'              => '',
	''                                                => '',
) as $in => $want ) {
	same( $want, ZJOB_Sign_Homes::street_words( (string) $in ), 'the street of "' . $in . '"' );
}
ZDZ_Maps::$last = true;
same( array( 'Musterstraße', 'Musterstraße', 'Example Ave' ), array( $S::street_words( 'Musterstraße 12a, 12345 Musterstadt' ), $S::street_words( '12, Musterstraße, Musterstadt, 12345' ), $S::street_words( '12 EXAMPLE AVE, SPRINGFIELD' ) ), 'where a country writes the number last, it is taken off the end' );
ZDZ_Maps::$last = false;
$P = $home( '2026-12-06 18:00:00', 1200, array( 'address' => '88 Example Ct Quinn Exampleton, Springfield, NY 10001', 'geocoder' => 'filter' ) );
$street = static function () use ( $ask, $P ) { return array_column( $ask( ALEX )['homes'], 'street', 'project_id' )[ $P ] ?? null; };
same( '', $street(), 'the words of a resolver that may hand an address back as typed are not shown' );
add_filter( 'zjob_sign_home_geocoders', static function ( $l ) { $l[] = 'filter'; return $l; } );
same( 'Example Ct Quinn Exampleton', $street(), 'until the business names it as one whose words are a map\'s own' );
remove_all_filters( 'zjob_sign_home_geocoders' );
add_filter( 'zdz_media_geocode_provider_label', static function () { return 'filter'; } );
ok( '' !== $street(), 'the site\'s own geocoder is one, whatever the business calls it' );
remove_all_filters( 'zdz_media_geocode_provider_label' );

section( 'What the homeowner said' );
$notes = static function () use ( $wpdb ) { return $wpdb->get_results( 'SELECT * FROM wp_zdz_job_notes ORDER BY id', ARRAY_A ); };
same( array( array( 'ok' => true, 'note_id' => 0 ), array(), array() ), array( $said( ALEX, $A, 'check' ), $notes(), $GLOBALS['dms'] ), 'asking whether Alex could answer keeps nothing and tells nobody' );
$x = $said( ALEX, $A, 'yes', array( 'asked' => true ) );
$k = $notes();
same( array( true, 1, 'Yard sign at this home: the homeowner said yes. Asked by Alex Example, Fri Dec 11.', (string) ALEX, 'internal' ), array( $x['ok'], count( $k ), $k[0]['body'], $k[0]['author_id'], $k[0]['visibility'] ), 'a yes is a note of the team on the Project, with who asked and the day' );
same( array( (int) $k[0]['id'], 1 ), array( $x['note_id'], $x['notified'] ), 'the asker is told which note, and how many people heard' );
same( array( array( ALEX, SAM ) ), array_map( static function ( $d ) { return array_slice( $d, 0, 2 ); }, $GLOBALS['dms'] ), 'Sam, who did the work, is told; Alex is not told what Alex did' );
ok( false !== strpos( $GLOBALS['dms'][0][2], 'the homeowner said yes' ) && false !== strpos( $GLOBALS['dms'][0][2], $A ), 'with the line and a way to the Project', $GLOBALS['dms'][0] );
add_filter( 'zdz_job_notify_sender', static function () { return CASEY; } );
$GLOBALS['dms'] = array();
$said( MORGAN, $A, 'no' );
$said( ALEX, $A, 'no' );
same( array( ALEX, SAM, SAM ), array_column( $GLOBALS['dms'], 1 ), 'nor when one account sends all of these messages' );
remove_all_filters( 'zdz_job_notify_sender' );
$wpdb->query( 'DELETE FROM wp_zdz_job_notes WHERE author_id = ' . ALEX . ' AND id > ' . (int) $x['note_id'] );
$said( ALEX, $A, 'no', array( 'was' => 'yes', 'asked' => 1 ) );
$k = array_column( $notes(), 'body' );
same( 'Yard sign at this home: the homeowner said no. Recorded by Morgan Example, Fri Dec 11. This home will not be offered for a yard sign again.', $k[1], 'a no somebody else wrote down says so' );
same( 'Yard sign at this home: the homeowner changed their mind and said no. Asked by Alex Example, Fri Dec 11. This home will not be offered for a yard sign again.', $k[2], 'and a yes taken back is said as that' );
$jobs = Zjob_Project::jobs_for( $K );
$said( ALEX, $K, 'yes' );
$all = $notes();
same( (string) max( array_map( 'intval', array_column( $jobs, 'id' ) ) ), end( $all )['job_id'], 'it goes on the Project\'s newest job' );
$before = array( count( $notes() ), count( $GLOBALS['dms'] ) );
foreach ( array(
	array( ALEX, $A, 'maybe', 'bad' ), array( ALEX, '', 'yes', 'bad' ), array( ALEX, 12, 'yes', 'bad' ), array( ALEX, array( $A ), 'yes', 'bad' ), array( 0, $A, 'yes', 'bad' ), array( ALEX, $A, array( 'yes' ), 'bad' ),
	array( DEVICE, $A, 'yes', 'not_here' ), array( VIEWER, $A, 'no', 'not_here' ), array( ALEX, '01J8ZQ4T7M0000000000000009', 'yes', 'gone' ),
	array( BLAKE, $A, 'yes', 'not_yours' ), array( BLAKE, $A, 'check', 'not_yours' ),
) as $q ) {
	$x = $said( $q[0], $q[1], $q[2] );
	same( array( false, $q[3] ), array( $x['ok'], $x['code'] ), 'refused as ' . $q[3] );
	ok( '' !== $x['message'], 'and in words' );
}
$wpdb->fail = 'INSERT INTO `wp_zdz_job_notes`';
same( 'not_saved', $said( ALEX, $A, 'yes' )['code'], 'a note that could not be saved is said' );
$wpdb->fail = 'FROM wp_zdz_work_items';
same( 'not_saved', $said( ALEX, $A, 'yes' )['code'], 'and a Project that could not be read is never called gone' );
$wpdb->fail = '';
same( $before, array( count( $notes() ), count( $GLOBALS['dms'] ) ), 'none of these left a note or told anybody' );
same( 'theirs', apply_filters( 'zjob_sign_home_answer', 'theirs', array() ), 'an answer somebody gave already is left alone' );

section( 'More homes than one answer holds' );
$here = $at( 50000 );
$ids  = array();
for ( $i = 0; $i < 61; $i++ ) {
	$ids[] = $home( gmdate( 'Y-m-d H:i:s', strtotime( '2026-10-01 16:00:00 UTC' ) + 86400 * $i ), 50000 + $i );
}
$q = array( 'points' => array( $here ), 'm' => 400 );
$x = $ask( ALEX, $q );
same( array( 60, true, array_slice( array_reverse( $ids ), 0, 60 ) ), array( $x['count'], $x['cut'], $who( $x ) ), 'the sixty newest, and that there are more' );
$wpdb->update( 'wp_zdz_jobs', array( 'status' => 'open' ), array( 'id' => (int) Zjob_Project::jobs_for( $ids[0] )[0]['id'] ) );
$x = $ask( ALEX, $q );
same( array( 60, false ), array( $x['count'], $x['cut'] ), 'exactly sixty is all of them' );

section( 'A business\'s own numbers, from its pack' );
$files = array( 'rules' => array( 'marketing' => array( 'sign_homes' => array( 'days' => 365, 'near_days' => '60', 'near_m' => 50, 'colour' => 'red' ), 'sign_days' => array( 'home' => 14 ) ) ) );
$plan  = ZJOB_Pack::plan( $files );
same( array( array( 'zjob_sign_homes' => array( 'days' => 365, 'near_days' => 60 ) ), array( 'rules.marketing.sign_homes.near_m', 'rules.marketing.sign_homes.colour' ) ), array( $plan['write'], array_column( $plan['refused'], 'path' ) ), 'what fits is taken, and what does not is refused by name' );
$was = ZJOB_Pack::snapshot( $files );
$p   = ZJOB_Pack::preview( $files )[0];
same( array( 'rules', 'marketing.sign_homes', 'days: 365, near_days: 60' ), array( $p['file'], $p['path'], $p['to'] ), 'shown before it is applied' );
ZJOB_Pack::apply( $files );
same( array( 'days' => 365, 'near_days' => 60, 'near_m' => 400 ), $S::rules(), 'then used, with the usual one for what the pack leaves out' );
ZJOB_Pack::restore( $was );
same( array( 'days' => 180, 'near_days' => 90, 'near_m' => 400 ), $S::rules(), 'and put back as it was' );
$c = ZJOB_Pack::register( array() )['jobs'];
same( array( true, array( 'marketing.sign_homes', 'jobs.ask_finished', 'jobs.solo_operator', 'jobs.time_rule', 'jobs.rules', 'jobs.repair_words', 'jobs.purchase_orders', 'jobs.orders', 'jobs.order_checks', 'jobs.teams_see_projects', 'jobs.photo_notes_for', 'jobs.log_repair', 'jobs.accepted_without_salesperson', 'jobs.group_homes', 'jobs.count_words' ) ), array( in_array( 'rules', $c['files'], true ), $c['paths']['rules'] ), 'this app reads those paths of the file and leaves the rest to others' );
finish();
