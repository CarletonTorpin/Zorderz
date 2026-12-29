<?php
/**
 * Prep moves a finished job's lead one stage on, and says so only when the CRM took the change.
 *
 * Run: php tests/unit/test-prep-lead-stage.php
 *
 * @package Zorderz\Tests
 */

define( 'ABSPATH', __DIR__ );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );

function __( $s ) { return $s; }
function get_option( $k, $d = false ) { return $d; }
$GLOBALS['kept'] = array();
function get_transient( $k ) { return $GLOBALS['kept'][ $k ][0] ?? false; }
function set_transient( $k, $v, $t ) { $GLOBALS['kept'][ $k ] = array( $v, $t ); return true; }

/** The CRM: one lead, three stages. $refuse: an edit is answered with an error. $down: nothing is answered. */
class Stage_Crm {
	public $refuse = false;
	public $down   = false;
	public $stage  = 12;
	public $notes  = array();
	const STAGES = array( array( 'id' => 11, 'name' => 'New', 'position' => 1 ), array( 'id' => 12, 'name' => 'Ready to cut', 'position' => 2 ), array( 'id' => 13, 'name' => 'Cut', 'position' => 3 ) );
	public function rpc_call( string $method, array $p = array() ) {
		if ( $this->down ) {
			return null;
		}
		switch ( $method ) {
			case 'findMilestones':
				return self::STAGES;
			case 'getLead':
				$at = array_values( array_filter( self::STAGES, function ( $s ) { return $s['id'] === $this->stage; } ) )[0];
				return array( 'id' => 5, 'rev' => '7', 'milestone' => $at, 'notes' => array() );
			case 'editLead':
				if ( $this->refuse ) {
					return null;
				}
				$this->stage = (int) $p['lead']['milestoneId'];
				return array( 'id' => 5 );
			case 'newNote':
				$this->notes[] = $p['note'];
				return array( 'id' => 1 );
		}
		return null;
	}
}
class ZPREP_Settings {
	public static $crm;
	public static function crm() { return self::$crm; }
	public static function cut_stage_name(): string { return 'Ready to cut'; }
	public static function disposition( ...$a ): void {}
}

require dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-crm.php';

$fail = 0;
$n    = 0;
function same( $want, $got, string $what ): void {
	global $fail, $n;
	++$n;
	if ( $want !== $got ) {
		++$fail;
		echo 'FAIL ', $what, "\n  want ", var_export( $want, true ), "\n  got  ", var_export( $got, true ), "\n";
	}
}
function crm( array $as = array() ): array {
	$GLOBALS['kept']     = array();
	ZPREP_Settings::$crm = new Stage_Crm();
	foreach ( $as as $k => $v ) {
		ZPREP_Settings::$crm->$k = $v;
	}
	return array( new ZPREP_Crm(), ZPREP_Settings::$crm );
}

// A finished job.
list( $c, $r ) = crm();
$got = $c->sync_completion( 5, 'Cut plan' );
same( array( true, true, 'Cut', 'advanced', 13 ), array( $got['note_ok'], $got['advance_ok'], $got['new_stage'], $got['advance_status'], $r->stage ), 'the lead moves one stage on' );

list( $c, $r ) = crm( array( 'refuse' => true ) );
$got = $c->sync_completion( 5, 'Cut plan' );
same( array( true, false, null, 12 ), array( $got['note_ok'], $got['advance_ok'], $got['new_stage'], $r->stage ), 'a change the CRM refused is not called done' );
same( true, 'advanced' !== $got['advance_status'] && 'at_last_stage' !== $got['advance_status'], 'nor is it a benign one' );

// An estimate approved in billing brings its lead to the cut stage.
list( $c, $r ) = crm( array( 'stage' => 11 ) );
$got = $c->promote_lead_to_cut( 5, 'why' );
same( array( true, 'Ready to cut', 12, array( 'why' ) ), array( $got['moved'], $got['to'], $r->stage, $r->notes ), 'the lead comes to the cut stage, with the reason' );
list( $c, $r ) = crm( array( 'stage' => 11, 'refuse' => true ) );
$got = $c->promote_lead_to_cut( 5, 'why' );
same( array( false, true, 11, array() ), array( $got['moved'], '' !== $got['error'], $r->stage, $r->notes ), 'refused: not moved, an error, and no note that says it was' );

// A CRM that is down for a moment does not take the stages away for the day.
list( $c, $r ) = crm();
$pipe = new ReflectionMethod( 'ZPREP_Crm', 'pipeline_milestones' );
$pipe->setAccessible( true );
$r->down = true;
same( array(), $pipe->invoke( $c, 0 ), '(no answer, no stages)' );
same( 600, end( $GLOBALS['kept'] )[1], 'asked again in ten minutes' );
$GLOBALS['kept'] = array();
$r->down = false;
same( 3, count( $pipe->invoke( $c, 0 ) ), 'the stages' );
same( 43200, end( $GLOBALS['kept'] )[1], 'kept for half a day' );

// The test on the settings page asks the CRM.
same( array( 'ok' => true, 'message' => 'The CRM answered.' ), $c->test(), 'it answers, and has the stage' );
$r->down = true;
same( false, $c->test()['ok'], 'a wrong key is not called configured' );

echo $fail ? "$fail of $n checks failed\n" : "$n checks ok\n";
exit( $fail ? 1 : 0 );
