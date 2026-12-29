<?php
/**
 * Who does what around a Project, and "Log a repair", as settings (ZJOB_Admin_People): a step given to people, to everybody
 * with a role, or to nobody in particular; who hears of an accepted estimate without a salesperson; the two lists of a
 * repair; and the same from an Identity Pack, which a revert takes back whole.
 *
 * Run: php zorderz-apps/apps/jobs/tests/test-who-does-what.php
 *
 * @package Zorderz\Jobs
 */

require __DIR__ . '/photos-kit.php';
function _x( $s, $c = '', $d = '' ) { return $s; }
foreach ( array( 'user-roles', 'identity-pack' ) as $c ) {
	require_once dirname( __DIR__, 4 ) . '/zorderz/inc/class-zdz-' . $c . '.php';
}
foreach ( array( 'accept-notice', 'project-orders', 'sign-homes', 'ask-finished', 'pack' ) as $f ) {
	require_once dirname( __DIR__ ) . '/includes/class-zjob-' . $f . '.php';
}
final class ZDZ_Party {
	public static function selectable_people( $a = array() ) {
		return array_map( static function ( $id ) { return array( 'id' => $id, 'name' => get_userdata( $id )->display_name, 'initials' => $GLOBALS['meta'][ $id ]['zdz_user_initials'] ?? '' ); }, array( MORGAN, ALEX, CASEY, RILEY, QUINN, DEVICE ) );
	}
}
foreach ( array( MORGAN => 'ME', ALEX => 'AE', CASEY => 'CE', RILEY => 'RE', QUINN => 'QE' ) as $id => $ini ) {
	$GLOBALS['meta'][ $id ]['zdz_user_initials'] = $ini;
}
$GLOBALS['roster'] = array( MORGAN, ALEX, CASEY, RILEY, QUINN, DEVICE );
$P = 'ZJOB_Admin_People';
$P::init();
$own = static function () use ( $P ): array { $P::flush_memo(); return ZJOB_My_Next::owners(); };
$opt = static function ( string $k ) { return $GLOBALS['options'][ $k ] ?? null; };

section( 'Nobody chosen' );
$GLOBALS['options'][ ZJOB_Project_Orders::OPT_OPERATORS ] = array( 'ids' => array( CASEY ) );
$as_ever = array( 'cut' => array( RILEY, QUINN ), 'order' => array( CASEY ), 'office' => array( CASEY ) );
same( $as_ever, $own(), 'a step goes on as it always did' );
$P::save( array( 'group_homes' => '1' ) );
same( $as_ever, $own(), 'a page saved with nobody ticked changes nobody\'s work' );
same( array( 'codes' => array(), 'admins' => true ), $opt( ZJOB_Accept_Notice::OPT_FALLBACK ), 'and the administrators hear of an estimate nobody sold' );
same( array( true, false ), array( ZJOB_Project_Homes::on(), ZJOB_Repair_Log::on() ), 'one house one card; no repair is logged' );

section( 'Somebody chosen' );
$P::save( array( 'who' => array( 'office' => array( (string) ALEX, (string) DEVICE, 'x' ), 'order' => array( (string) RILEY ) ), 'roles' => array( 'office' => array( 'zdz_operator', 'zdz_general', 'nothing' ), 'cut' => array( 'zdz_sales' ) ) ) );
$o = $own();
same( array( ALEX ), $o['cut'], 'everybody with the role' );
same( array( RILEY ), $o['order'], 'one person' );
same( array( ALEX, CASEY ), $o['office'], 'people and a role together; never the shared device or its role' );
same( false, ZJOB_Project_Homes::on(), 'and what was unticked is off' );
$P::save( array( 'roles' => array( 'cut' => array( 'zdz_admin' ) ) ) );
same( array( RILEY, QUINN ), $own()['cut'], 'a role nobody holds leaves the step with whoever had it, never with nobody' );

section( 'The two lists of a repair' );
$list = array( 'ZJOB_Repair_Log', 'clean_list' );
same( array( 'gate' => 'Garden gate', 'new_cord' => 'New cord' ), $list( "gate = Garden gate\r\nNew cord\n\n = \n" ), 'a line each' );
same( array( 'gate' => 'Gate' ), $list( array( 'gate' => 'Gate', 'x' => '' ) ), 'by their names' );
same( array( 'gate' => 'Gate', 'lamp' => 'Lamp' ), $list( array( array( 'slug' => 'gate', 'label' => 'Gate' ), 'Lamp' ) ), 'or as a list' );
$two = $list( "Replaced the whole lower frame\nReplaced the whole lower board\n\xD0\x94\xD0\xB2\xD0\xB5\xD1\x80\xD1\x8C\n\xD0\x9E\xD0\xBA\xD0\xBD\xD0\xBE" );
same( 4, count( $two ), 'labels that begin alike, and labels in another script, stay apart' );
same( $two, $list( ZJOB_Rules::lines_of( $two ) ), 'what the form shows reads back as the same list' );
$many = $list( implode( "\n", array_map( static function ( $i ) { return $i . str_repeat( 'x', 40 ) . ' = Entry ' . $i; }, range( 1, 60 ) ) ) );
ok( ZJOB_Repair_Log::MAX_KINDS === count( $many ) && 1000 >= strlen( implode( ',', array_keys( $many ) ) ), 'and all of them ticked still fit where a repair is kept' );
same( array(), $list( null ), 'nothing is an empty list' );

section( 'From an Identity Pack' );
$files = array(
	'flows' => array( 'steps' => array( 'cut' => array( 'kinds' => array( 'fences' ), 'who' => array( 'RE', 'zdz_operator', 'ZZ' ) ), 'office' => array( 'who' => array( 'CE' ) ) ) ),
	'rules' => array( 'jobs' => array(
		'log_repair'                   => array( 'on' => true, 'products' => array( 'gate' => 'Gate' ), 'work' => array( 'Painted' ), 'colour' => 1 ),
		'accepted_without_salesperson' => array( 'people' => array( 'CE' ), 'administrators' => false ),
		'group_homes'                  => false,
		'rules'                        => array( 'board_days' => 300, 'finish_photos' => 0 ),
	) ),
);
$GLOBALS['options'][ ZJOB_My_Next::OWNERS_OPTION ] = array( 'order' => array( ALEX ) );
$before = $GLOBALS['options'];
$kept   = ZJOB_Pack::snapshot( $files );
$plan   = ZJOB_Pack::plan( $files );
same( array( 'flows.steps.cut.who.ZZ', 'rules.jobs.log_repair.colour' ), array_column( $plan['refused'], 'path' ), 'what it cannot use is refused, and named' );
same( array(), array_values( array_diff( array_keys( $plan['write'] ), array_keys( ZJOB_Pack::OPTIONS ) ) ), 'every option it writes is one it can put back' );
ok( in_array( 'cut: Riley Example, Operator; order: Alex Example; office: Casey Example', array_column( ZJOB_Pack::preview( $files ), 'to' ), true ), 'the preview names who it is', array_column( ZJOB_Pack::preview( $files ), 'to' ) );
ZJOB_Pack::apply( $files );
same( array( 'cut' => array( RILEY, CASEY ), 'order' => array( ALEX ), 'office' => array( CASEY ) ), $own(), 'a step the pack does not name stays' );
same( array( true, array( 'gate' => 'Gate' ), array( 'painted' => 'Painted' ) ), array( ZJOB_Repair_Log::on(), ZJOB_Repair_Log::products(), ZJOB_Repair_Log::work_kinds() ), 'repairs are logged, with its lists' );
same( array( array( 'codes' => array( 'CE' ), 'admins' => false ), false, 300, 0 ), array( $opt( ZJOB_Accept_Notice::OPT_FALLBACK ), ZJOB_Project_Homes::on(), ZJOB_Rules::get( 'board_days' ), ZJOB_Rules::get( 'finish_photos' ) ), 'and the rest' );
same( array( CASEY ), ZJOB_Accept_Notice::fallback_people(), 'who is told now' );
ZJOB_Pack::restore( $kept );
same( $before, $GLOBALS['options'], 'a revert puts all of it back as it was' );
$plan = ZJOB_Pack::plan( array( 'flows' => array( 'steps' => array( 'cut' => array( 'who' => array( 'ZZ' ) ) ) ), 'rules' => array( 'jobs' => array( 'log_repair' => array( 'on' => 'yes', 'products' => 3 ), 'accepted_without_salesperson' => 'CE', 'group_homes' => 'no' ) ) ) );
same( array( array(), 5 ), array( $plan['write'], count( $plan['refused'] ) ), 'a pack that says nothing usable writes nothing' );
$GLOBALS['options'][ ZJOB_Accept_Notice::OPT_FALLBACK ] = array( 'codes' => array( 'QQ' ), 'admins' => false );
same( array( MORGAN ), ZJOB_Accept_Notice::fallback_people(), 'initials nobody has any more: the administrators are told, never nobody' );

finish();
