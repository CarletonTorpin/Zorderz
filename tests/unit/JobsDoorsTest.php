<?php
/**
 * What the Jobs screens are given to open: the codes of a job, a Project, and its estimates (ZJOB_Sealed, ZJOB_Part_Codes),
 * always with the vault's own yes or no and never a code; and one Project's jobs out of a person's own list.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/privacy-stubs.php';
$zdz_jd = dirname( __DIR__, 2 );
require_once $zdz_jd . '/zorderz/inc/class-zdz-hierarchy.php';
require_once $zdz_jd . '/zorderz/inc/class-zdz-capabilities.php';
require_once $zdz_jd . '/zorderz/inc/class-zdz-sealed.php';
require_once $zdz_jd . '/zorderz/inc/class-zdz-user-media.php';
foreach ( array( 'db', 'scope', 'jobs', 'project', 'project-refs', 'project-parts', 'project-photos', 'sealed', 'ajax' ) as $zdz_jd_c ) {
	require_once $zdz_jd . '/zorderz-apps/apps/jobs/includes/class-zjob-' . $zdz_jd_c . '.php';
}
require_once $zdz_jd . '/zorderz-apps/apps/jobs/includes/parts/class-zjob-part-codes.php';

/** The vault's table, the jobs, and every statement asked. */
final class ZDZ_Test_JDoors_DB extends ZDZ_Test_Vault_DB {
	public $jobs  = array();
	public $asked = array();

	public function get_row( $sql, $out = null ) {
		if ( preg_match( '/zdz_jobs WHERE id = (\d+)/s', $sql, $m ) ) {
			return $this->jobs[ (int) $m[1] ] ?? null;
		}
		return parent::get_row( $sql, $out );
	}
	public function get_col( $sql ) {
		$this->asked[] = $sql;
		$sealed        = $this->tables['wp_zdz_sealed'] ?? array();
		if ( preg_match( "/^SELECT id FROM .*scope_type = '(\w+)' AND scope_id = '(\w+)'/", $sql, $m ) ) {
			return array_reverse( array_column( array_filter( $sealed, static function ( $r ) use ( $m ) { return $r['scope_type'] === $m[1] && (string) $r['scope_id'] === $m[2]; } ), 'id' ) );
		}
		if ( preg_match( "/^SELECT DISTINCT scope_id .*scope_type = '(\w+)' AND scope_id IN \(([^)]*)\)/", $sql, $m ) ) {
			$in = array_map( static function ( $s ) { return trim( $s, "'" ); }, explode( ',', $m[2] ) );
			return array_values( array_unique( array_column( array_filter( $sealed, static function ( $r ) use ( $m, $in ) { return $r['scope_type'] === $m[1] && in_array( (string) $r['scope_id'], $in, true ); } ), 'scope_id' ) ) );
		}
		return array();
	}
	public function get_results( $sql, $out = null ) {
		$this->asked[] = $sql;
		if ( ! preg_match( '/ id IN \(([\d,]+)\)/', $sql, $m ) ) {
			return array_values( $this->jobs );
		}
		return array_values( array_intersect_key( $this->jobs, array_flip( explode( ',', $m[1] ) ) ) );
	}
}

final class JobsDoorsTest extends TestCase {

	const PID   = '01J8ZQ4T7M0000000000000001';
	const ADMIN = 3;
	const CREW  = 4;
	const OTHER = 5;
	const KIOSK = 6;

	/** @var ZDZ_Test_JDoors_DB */
	private $db;
	private $was;

	protected function setUp(): void {
		$this->was       = $GLOBALS['wpdb'] ?? null;
		$this->db        = new ZDZ_Test_JDoors_DB();
		$GLOBALS['wpdb'] = $this->db;
		$GLOBALS['zdz_test_user_roles'] = array( self::ADMIN => array( 'administrator' ), self::CREW => array( 'zdz_tech' ), self::OTHER => array( 'zdz_tech' ), self::KIOSK => array( 'zdz_general' ) );
		$GLOBALS['zdz_test_filters']    = array( 'zdz_sealed_may_open' => array( 'ZJOB_Sealed', 'may_open' ) );
		ZDZ_Sealed::reset_state();
		ZDZ_Capabilities::flush();
		ZJOB_Scope::flush_memo();
		ZJOB_Sealed::flush_memo();
		ZJOB_Project_Parts::reset();
		$today = gmdate( 'Y-m-d 12:00:00' );
		$job   = array( 'component' => 'service', 'status' => 'open', 'assigned_user_id' => self::CREW, 'created_by' => 9, 'scheduled_appt_id' => 0, 'scheduled_start_utc' => $today, 'scheduled_end_utc' => $today, 'customer_name' => 'Casey Exampleton', 'access_notes' => '[gate code sealed]' );
		foreach ( array( 12, 13 ) as $id ) {
			$this->db->jobs[ $id ] = array( 'id' => $id ) + $job;
		}
		$this->db->jobs[13]['scheduled_start_utc'] = $this->db->jobs[13]['scheduled_end_utc'] = '2020-01-06 12:00:00';
		ZDZ_Sealed::seal( 'gate', '4821', array( 'job', 12 ) );            // 1
		ZDZ_Sealed::seal( 'lockbox', '5521', array( 'job', 13 ) );         // 2: another day's job
		ZDZ_Sealed::seal( 'alarm', '5871', array( 'job', 'p' . self::PID ) ); // 3
		ZDZ_Sealed::seal( 'gate', '2468', array( 'estimate', 7 ) );        // 4
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->was;
		unset( $GLOBALS['zdz_test_options'], $GLOBALS['zdz_test_filters'], $GLOBALS['zdz_test_user_roles'], $GLOBALS['zdz_test_current_user'] );
		ZDZ_Sealed::reset_state();
		ZDZ_Capabilities::flush();
		ZJOB_Scope::flush_memo();
		ZJOB_Sealed::flush_memo();
		ZJOB_Project_Parts::reset();
	}

	private static function yes( array $rows ): array {
		return array_column( $rows, 'may_open', 'id' );
	}

	/* ── codes ────────────────────────────────────────────────────────────── */

	public function test_a_card_lists_its_codes_with_the_vaults_own_yes_or_no_and_never_a_code(): void {
		$cards = array( array( 'id' => 12 ), array( 'id' => 13 ), array( 'id' => 14 ) );
		$crew  = ZJOB_Sealed::on_cards( $cards, self::CREW );
		$this->assertSame( array( 1 => true ), self::yes( $crew[0]['sealed'] ), 'on it today' );
		$this->assertSame( array( 2 => false ), self::yes( $crew[1]['sealed'] ), 'theirs, on another day' );
		$this->assertSame( array(), $crew[2]['sealed'] );
		$this->assertSame( array( 'id', 'kind', 'label', 'added', 'may_open' ), array_keys( $crew[0]['sealed'][0] ) );
		$this->assertDoesNotMatchRegularExpression( '/4821|5521/', (string) json_encode( $crew ) );
		$this->assertSame( array( 1 => false ), self::yes( ZJOB_Sealed::on_cards( $cards, self::OTHER )[0]['sealed'] ), 'not on it' );
		$this->assertSame( array( 2 => true ), self::yes( ZJOB_Sealed::on_cards( $cards, self::ADMIN )[1]['sealed'] ) );
		$this->assertSame( array(), ZJOB_Sealed::on_cards( $cards, self::KIOSK )[0]['sealed'], 'the shared device is not told there is one' );
		$this->assertSame( array(), preg_grep( "/scope_id = '14'/", $this->db->asked ), 'a job without a code costs no read of its own' );
	}

	public function test_an_opened_job_says_how_to_get_in(): void {
		$a = ZJOB_Sealed::of_job( $this->db->jobs[12], self::CREW );
		$this->assertSame( '[gate code sealed]', $a['notes'] );
		$this->assertSame( array( 1 => true ), self::yes( $a['sealed'] ) );
	}

	public function test_an_opened_project_groups_its_own_its_jobs_and_its_estimates(): void {
		$g = ZJOB_Sealed::of_project( self::PID, array( $this->db->jobs[12] ), array( '7', '8' ), self::ADMIN );
		$this->assertSame( array( '', 'service', 'estimate' ), array_map( 'strtolower', array_column( $g, 'of' ) ) );
		$this->assertSame( array( array( 3 ), array( 1 ), array( 4 ) ), array_map( static function ( $x ) { return array_column( $x['sealed'], 'id' ); }, $g ), 'job 13 is not one this person sees: its codes are not named' );
	}

	public function test_the_part_leaves_out_what_this_person_may_not_open_and_says_nothing_when_nothing_is_left(): void {
		ZJOB_Part_Codes::init();
		$seen = array_values( $this->db->jobs );
		$d    = ZJOB_Project_Parts::detail( array( 'id' => self::PID ), $seen, self::CREW, $seen );
		$this->assertCount( 1, $d['codes']['groups'], 'their job of today, not the one of another day' );
		$this->assertSame( array( 1 ), array_column( $d['codes']['groups'][0]['sealed'], 'id' ) );
		$this->assertSame( array(), ZJOB_Project_Parts::detail( array( 'id' => self::PID ), $seen, self::OTHER, $seen ) );
	}

	public function test_estimates_gets_a_plain_yes_for_somebody_on_the_work_today(): void {
		$GLOBALS['zdz_test_filters'] = array();
		$this->assertTrue( ZJOB_Sealed::estimate_visit_today( true, 7, self::OTHER ), 'another app\'s yes stands' );
		$this->assertFalse( ZJOB_Sealed::estimate_visit_today( false, 0, self::CREW ) );
		$this->assertTrue( ZJOB_Sealed::estimate_visit_today( false, 7, self::CREW ), 'a job of it today' );
		$this->assertFalse( ZJOB_Sealed::estimate_visit_today( false, 7, self::OTHER ) );
	}

	/* ── one Project's jobs ───────────────────────────────────────────────── */

	private function project_jobs( int $uid, string $pid ): array {
		$m = new ReflectionMethod( 'ZJOB_AJAX', 'project_jobs' );
		$m->setAccessible( true );
		return $m->invoke( null, $uid, $pid );
	}

	public function test_a_project_only_narrows_the_persons_own_list(): void {
		$all = ZJOB_Jobs::list_for( self::CREW );
		$sql = end( $this->db->asked );
		$this->db->asked = array();
		$one = ZJOB_Jobs::list_for( self::CREW, '', array( 12, '12', 0, 'x' ) );
		$this->assertCount( 2, $all );
		$this->assertSame( array( 12 ), array_column( $one, 'id' ) );
		$this->assertSame( $sql, str_replace( ' AND id IN (12)', '', $this->db->asked[0] ), 'every other rule of the list as it was' );
		$this->db->asked = array();
		$this->assertSame( array(), ZJOB_Jobs::list_for( self::CREW, '', array() ), 'a Project without jobs is not every job' );
		$this->assertSame( array(), $this->db->asked );
	}

	public function test_a_project_with_nothing_for_this_person_is_not_named(): void {
		$this->assertSame( array( array(), null ), $this->project_jobs( self::CREW, self::PID ), 'none of its jobs is on their list' );
		$this->assertSame( array( array(), null ), $this->project_jobs( self::CREW, "x' OR 1=1" ) );
		$this->assertSame( array( array(), null ), $this->project_jobs( self::CREW, '' ) );
	}

	/* ── whom a photo belongs to ──────────────────────────────────────────── */

	public function test_the_owner_of_a_photo_is_named_only_to_whoever_may_move_it(): void {
		$row = array( 'id' => 5, 'photographer_id' => self::CREW, 'title' => 'Photo', 'captured_at' => '2026-10-14 10:05:00', 'source_app' => 'zdz-camera', 'media_type' => 'photo', 'file_url' => '', 'thumbnail_url' => '' );
		$this->assertSame( self::CREW, ZJOB_Project_Photos::item( $row, self::ADMIN )['owner_id'] );
		foreach ( array( self::CREW, self::OTHER, self::KIOSK ) as $uid ) {
			$this->assertArrayNotHasKey( 'owner_id', ZJOB_Project_Photos::item( $row, $uid ), "person $uid" );
		}
	}
}
