<?php
/**
 * Whoever asks WordPress for the accounts gets the answer in the shape that was asked for, whatever another part of the site
 * asked just before (zorderz/inc/user-list-cache.php). A background job that got the other shape saw one account, or none.
 *
 * @package Zorderz\Tests
 */

final class UserListsTest extends ZDZ_Database_Case {

	public function test_each_way_of_asking_keeps_its_own_answer(): void {
		$sam  = $this->person( 'sam' );
		$ids  = array( 'role' => 'zdz_sales', 'fields' => 'ID', 'number' => -1 );
		$rows = array( 'fields' => array( 'ID' ) ) + $ids;
		$odd  = array( 'fields' => array( 'ID', 'roles' ) ) + $ids;
		$all  = array( 'fields' => 'all' ) + $ids;
		$two  = array( 'fields' => array( 'ID', 'display_name' ) ) + $ids;
		foreach ( array( array( $rows, $ids, $all, $odd ), array( $ids, $odd, $all, $rows ), array( $all, $rows, $ids, $two ) ) as $order ) {
			wp_cache_set_users_last_changed();
			foreach ( array_merge( $order, $order ) as $ask ) {
				$got = get_users( $ask );
				$this->assertCount( 1, $got );
				if ( 'ID' === $ask['fields'] ) {
					$this->assertSame( (string) $sam, (string) ( is_scalar( $got[0] ) ? $got[0] : 'a row' ) );
				} elseif ( 'all' === $ask['fields'] ) {
					$this->assertInstanceOf( WP_User::class, $got[0] );
					$this->assertSame( $sam, $got[0]->ID );
				} else {
					$this->assertIsObject( $got[0] );
					$this->assertSame( $sam, (int) $got[0]->ID );
				}
			}
		}
	}
}
