<?php
/**
 * A file read in under Tools → Zorderz Data sets who may let others in only on a new site.
 *
 * @package Zorderz\Tests
 */

final class SetupFileDoorsTest extends ZDZ_Database_Case {

	private function read_in( array $options ): array {
		return ZDZ_Data_Portability::import_bundle( array( 'zorderz_data_bundle' => array( 'format_version' => 1, 'source_url' => '', 'zorderz_version' => '2.1.2', 'made_with' => 'A setup page' ), 'options' => $options ), array( 'dry_run' => false ) );
	}

	public function test_a_site_at_work_keeps_its_own_word(): void {
		$alex  = $this->person( 'Alex Reed', 'administrator' );
		$robin = $this->person( 'Robin Hale', 'zdz_sales' );
		wp_set_current_user( $alex );
		$res = $this->read_in( array( 'zdz_signin_managers' => array( $alex ), 'zdz_signin_issuer' => array( 'uid' => $robin, 'scope' => 'anyone' ), 'zjob_solo_operator' => 1 ) );
		$this->assertSame( array( null, null, 1 ), array( get_option( 'zdz_signin_managers', null ), get_option( 'zdz_signin_issuer', null ), (int) $res['options'] ) );
		$this->assertCount( 2, preg_grep( '/^option:zdz_signin_\w+ \(who gets in is decided on this site\)$/', $res['skipped'] ) );
	}

	public function test_a_new_site_takes_it(): void {
		foreach ( get_users( array( 'fields' => 'ID' ) ) as $id ) {
			if ( 1 !== (int) $id ) {
				wp_delete_user( (int) $id );
			}
		}
		wp_set_current_user( 1 );
		$this->read_in( array( 'zdz_signin_managers' => array( 1 ) ) );
		$this->assertSame( array( 1 ), get_option( 'zdz_signin_managers', null ) );
		$this->read_in( array( 'zdz_signin_managers' => array( 7 ) ) );
		$this->assertSame( array( 1 ), get_option( 'zdz_signin_managers', null ), 'once' );
	}
}
