<?php
/**
 * The statements behind the Projects list: where each Project stands (one row each, replaced as a whole), the sections with
 * their numbers and pages, the search, and the marks people make, each written only while it still says what was on the page.
 *
 * @package Zorderz\Tests
 */

final class StatementsProjectsListTest extends ZDZ_Database_Case {

	/** @var int */
	private $boss, $seller;

	public function set_up() {
		parent::set_up();
		$this->boss   = $this->person( 'Morgan Reed', 'administrator' );
		$this->seller = $this->person( 'Jordan Hill' );
		update_option( Zjob_Project::FLOOR_OPTION, '1', false );
		self::forget();
	}

	public function tear_down() {
		ZJOB_Part_Stage::$now = null;
		parent::tear_down();
		self::forget();
	}

	private static function forget(): void {
		foreach ( array( 'ZJOB_Project_PV_Test', 'ZJOB_Part_Stage', 'ZJOB_Part_Search', 'ZJOB_Stage_Rules', 'ZJOB_Scope' ) as $class ) {
			$class::flush_memo();
		}
		ZDZ_Data_Permissions::flush_cache();
	}

	private static function ago( float $days ): string {
		return gmdate( 'Y-m-d H:i:s', time() - (int) ( $days * 86400 ) );
	}

	private function quote( string $name, string $street, float $days, array $more = array() ): array {
		$id = $this->put( 'zest_estimates', $more + array( 'items_json' => '[]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'created_at' => self::ago( $days ), 'customer_name' => $name,
			'customer_street' => $street, 'customer_city' => 'Springfield', 'created_by' => $this->seller, 'status' => 'sent' ) );
		return array( $id, Zjob_Project::ensure_for_estimate( $id ) );
	}

	private function job( int $estimate, string $status, float $days ): int {
		return $this->put( 'zdz_jobs', array( 'customer_name' => 'Casey Example', 'customer_address' => '5 Example Street, Springfield', 'status' => $status, 'estimate_id' => $estimate, 'component' => 'service', 'created_at' => self::ago( $days + 1 ),
			'updated_at' => self::ago( $days ), 'closed_at' => 'done' === $status ? self::ago( $days ) : null, 'created_by' => $this->seller, 'assigned_user_id' => $this->seller ) );
	}

	public function test_the_tables_are_there(): void {
		$this->assertTrue( ZJOB_Part_Stage::ready() );
		$this->assertTrue( ZJOB_Project_Marks::ready() );
		$this->assertSame( 'copy', ( require ZJOB_DIR . 'company-data.php' )['tables']['zjob_project_stage'][0] );
	}

	public function test_the_list_is_counted_paged_and_searched_by_statements(): void {
		list( $e1, $open )  = $this->quote( 'Casey Example', '1 Example Street', 3 );
		list( $e2, $quiet ) = $this->quote( 'Riley Sample', '2 Example Street', 90 );
		list( $e3, $sold )  = $this->quote( "Sam O'Example", '3 Example Street', 9, array( 'status' => 'accepted', 'accepted_at' => self::ago( 1 ) ) );
		list( $e4, $done )  = $this->quote( 'José Example', '4 Example Street', 60 );
		$this->job( $e4, 'done', 2 );
		$this->job( $e4, 'cancelled', 2 );
		list( $e5, $work )  = $this->quote( 'Blake Example', '5 Example Street', 60 );
		$this->job( $e5, 'open', 1 );
		$ids = array( $open, $quiet, $sold, $done, $work );
		$this->assertSame( array(), array_diff( $ids, ZJOB_Part_Stage::due( 100 ) ), 'a Project without a row is the next to be placed' );
		$this->assertSame( 5, ZJOB_Part_Stage::refresh( $ids ) );
		$this->assertSame( 5, ZJOB_Part_Stage::refresh( $ids ), 'written again over what is there' );
		$this->assertSame( array(), array_intersect( $ids, ZJOB_Part_Stage::due( 100 ) ) );

		$s = 'ZJOB_Part_Search';
		foreach ( array( array( $this->boss, 'all' ), array( $this->seller, 'mine' ) ) as list( $uid, $view ) ) {
			$n = $s::counts( $uid, $view );
			$this->assertSame( array( 2, 1, 1, 1 ), array( $n['working'], $n['quote'], $n['done'], $n['older'] ), $view );
			$this->assertSame( array( $sold, $work ), array_keys( $s::page( $uid, $view, 'working' ) ) );
			$this->assertSame( array( $work ), array_keys( $s::page( $uid, $view, 'working', 1, 1 ) ), 'the next one' );
			$this->assertSame( array( $done ), array_keys( $s::page( $uid, $view, 'done', 0, 20, $ids, 'service' ) ), 'of one kind, among some' );
		}
		$this->assertSame( array( 'service' => 2 ), $s::kinds( $this->boss, 'all' ) );
		$other = $this->person( 'Alex Park' );
		update_user_meta( $other, 'zdz_data_permissions', array( 'view_team_projects' => 'deny' ) ); // no reading of others' work
		self::forget();
		$this->assertSame( 0, array_sum( $s::counts( $other, 'mine' ) ) );
		foreach ( array( 'jose' => $done, "o'example" => $sold, 'riley sample' => $quiet ) as $words => $pid ) {
			$this->assertSame( array( $pid ), $s::match( $words, $this->boss )['ids'], $words );
		}
		$this->assertSame( 0, $s::match( 'example', $other )['n'] );
		$this->assertSame( 5, $s::match( 'example', $this->boss )['n'] );

		// One home for two of them: the card is the first in the order, and the other rides on it.
		add_filter( 'zjob_project_client', $both = static function ( $c, $pid ) use ( $open, $sold ) { return in_array( $pid, array( $open, $sold ), true ) ? '77' : $c; }, 10, 2 );
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE {$GLOBALS['wpdb']->prefix}zest_estimates SET customer_street = '3 Example Street' WHERE id = %d", $e1 ) );
		ZJOB_Part_Stage::refresh( array( $open, $sold ) );
		remove_filter( 'zjob_project_client', $both, 10 );
		$page = $s::page( $this->boss, 'all', 'working' );
		$this->assertSame( array( 2, 0 ), array( $page[ $sold ] ?? 0, $s::counts( $this->boss, 'all' )['quote'] ) );
		$this->assertSame( array( $sold => array( $open ) ), $s::others( $this->boss, 'all', $page ) );
	}

	public function test_a_mark_is_written_once_and_never_over_another(): void {
		list( , $pid ) = $this->quote( 'Casey Example', '1 Example Street', 3 );
		$m    = 'ZJOB_Project_Marks';
		$t    = $m::token( 'open', $m::row( $pid ) );
		$done = array( 'installed_on' => '2026-10-02', 'installed_by' => $this->boss, 'installed_at' => self::ago( 0 ) );
		$this->assertSame( 'ok', $m::change( $pid, $t, $done, $this->boss, 'install_mark' ) );
		$this->assertSame( '2026-10-02', $m::row( $pid )['installed_on'] );
		$this->assertSame( 'stale', $m::change( $pid, $t, array( 'installed_on' => '2026-10-05' ) + $done, $this->boss, 'install_mark' ), 'from a page that still showed none' );
		$this->assertSame( array( '2026-10-02', 1 ), array( $m::row( $pid )['installed_on'], count( $m::history( $pid ) ) ) );
		$this->assertSame( array( $pid ), array_keys( $m::rows( array( $pid, 'none' ) ) ) );
		ZJOB_Part_Stage::refresh( array( $pid ) );
		$this->assertSame( array( 'installed', '2026-10-02' ), array( ZJOB_Part_Stage::rows( array( $pid ) )[ $pid ]['stage'], ZJOB_Part_Stage::rows( array( $pid ) )[ $pid ]['finished_on'] ) );
	}
}
