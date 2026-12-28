<?php
/**
 * Doorhangers: is a day a school day? The server's answer, for whoever plans by the same rules as the walk planner.
 *
 *   - Until the business states anything, Monday to Friday.
 *   - A day off is a range every year (over the new year too) or once, a date with its observed day, or the nth weekday of a
 *     month with days before and after it.
 *   - The answer is the one assets/walks.js gives in the page: both are asked about two years of days.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/doorhangers/includes/class-zdh-walk-rules.php';

final class DoorhangersSchoolDaysTest extends TestCase {

	protected function tearDown(): void { unset( $GLOBALS['zdz_test_options'][ ZDH_Walk_Rules::OPTION ] ); }

	private function state( array $rules ): void { $GLOBALS['zdz_test_options'][ ZDH_Walk_Rules::OPTION ] = $rules; }

	/** The days of $from to $to that are no school day, leaving out Saturdays and Sundays. */
	private function off( $from, $to ): array {
		$out = array();
		for ( $t = strtotime( "$from 12:00:00 UTC" ); $t <= strtotime( "$to 12:00:00 UTC" ); $t += 86400 ) {
			$d = gmdate( 'Y-m-d', $t );
			if ( (int) gmdate( 'N', $t ) <= 5 && ! ZDH_Walk_Rules::is_school_day( $d ) ) {
				$out[] = $d;
			}
		}
		return $out;
	}

	public function test_monday_to_friday_until_something_is_stated(): void {
		$this->assertSame( array( true, true, false, false ), array_map( array( 'ZDH_Walk_Rules', 'is_school_day' ), array( '2026-06-15', '2026-06-19', '2026-06-20', '2026-06-21' ) ) );
		foreach ( array( '', 'today', '2026-13-01', '2026-02-30', null, 20260615 ) as $bad ) {
			$this->assertFalse( ZDH_Walk_Rules::is_school_day( $bad ), 'not a day at all' );
		}
		$this->state( array( 'weekdays' => array( 'Sun', 'Mon', 'Tue', 'Wed', 'Thu' ) ) );
		$this->assertSame( array( true, false ), array( ZDH_Walk_Rules::is_school_day( '2026-06-21' ), ZDH_Walk_Rules::is_school_day( '2026-06-19' ) ), 'a week that starts on Sunday' );
	}

	public function test_days_off(): void {
		$this->state( array( 'closed' => array( '12-23 to 01-02', '2026-10-13', '4th Thu 11 -1 +1', '05-08 observed', '2026-06-15 to 2026-06-16' ) ) );
		$this->assertSame( array( '2026-12-23', '2026-12-24', '2026-12-25', '2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01' ), $this->off( '2026-12-20', '2027-01-10' ), 'over the new year, every year' );
		$this->assertSame( array( '2026-10-13' ), $this->off( '2026-10-01', '2026-10-31' ) );
		$this->assertSame( array(), $this->off( '2027-10-01', '2027-10-31' ), 'a day of one year only' );
		$this->assertSame( array( '2026-11-25', '2026-11-26', '2026-11-27' ), $this->off( '2026-11-01', '2026-11-30' ) );
		$this->assertSame( array( '2027-05-07' ), $this->off( '2027-05-01', '2027-05-31' ), 'on a Saturday: kept on the Friday' );
		$this->assertSame( array( '2026-06-15', '2026-06-16' ), $this->off( '2026-06-01', '2026-06-30' ) );
	}

	public function test_the_page_gives_the_same_answer(): void {
		$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) ); // sentinel:allow fixed command, no input
		if ( '' === $node ) {
			$this->markTestSkipped( 'no Node here' );
		}
		$this->state( array( 'weekdays' => array( 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat' ), 'closed' => array( '07-01 to 08-20', '12-23 to 01-02', '05-08 observed', '01-01 observed', '3rd Mon 01', 'last Mon 05 +1', '4th Thu 11 -1 +1', '5th Fri 01', '02-29', '2026-10-13' ) ) );
		$rules = ZDH_Walk_Rules::get();
		$this->assertCount( 10, $rules['closed'], 'every rule is read' );
		$js   = 'const vm=require("vm"),fs=require("fs"),w={ZDH_WALK_RULES:' . json_encode( $rules ) . '};w.window=w;w.globalThis=w;vm.createContext(w);'
			. 'vm.runInContext(fs.readFileSync(process.argv[1],"utf8"),w);let out="";'
			. 'for(let i=0;i<730;i++){out+=w.ZDH_WALKS.schoolDay(new Date(Date.UTC(2026,0,1+i,12)).toISOString().slice(0,10))?1:0;}process.stdout.write(out);';
		$file = dirname( __DIR__, 2 ) . '/zorderz-apps/apps/doorhangers/assets/walks.js';
		$page = (string) shell_exec( escapeshellarg( $node ) . ' -e ' . escapeshellarg( $js ) . ' ' . escapeshellarg( $file ) . ' 2>&1' ); // sentinel:allow every argument is escapeshellarg()'d
		$here = '';
		for ( $i = 0; $i < 730; $i++ ) {
			$here .= ZDH_Walk_Rules::is_school_day( gmdate( 'Y-m-d', gmmktime( 12, 0, 0, 1, 1 + $i, 2026 ) ), $rules ) ? '1' : '0';
		}
		$this->assertSame( 730, strlen( $page ), 'the page answered for every day' );
		$this->assertSame( $page, $here );
	}
}
