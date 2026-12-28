<?php
/**
 * Which folders of a mailbox are read, what each is called, and who sent a message that lies in one (ZIB_Folders,
 * ZIB_Ingest::normalize_graph_message(), ZIB_Supplier_Feed::skip_folder()): the rules, without a mailbox or a database.
 * StatementsMailFoldersTest runs the whole.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

if ( ! function_exists( 'wp_check_invalid_utf8' ) ) {
	function wp_check_invalid_utf8( $s, $strip = false ) {
		return 1 === preg_match( '//u', (string) $s ) ? (string) $s : ( $strip ? (string) iconv( 'utf-8', 'utf-8//IGNORE', (string) $s ) : '' );
	}
}
foreach ( array( 'folders', 'ingest', 'graph', 'supplier-feed' ) as $zdz_mailf_f ) {
	require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/inbox/includes/class-zib-' . $zdz_mailf_f . '.php';
}
unset( $zdz_mailf_f );

final class InboxFoldersTest extends TestCase {

	private $saved = array();

	protected function setUp(): void {
		$this->saved = array( $GLOBALS['zdz_test_options'] ?? null );
	}

	protected function tearDown(): void {
		$GLOBALS['zdz_test_options'] = $this->saved[0];
	}

	public function test_off_until_it_is_pressed(): void {
		$GLOBALS['zdz_test_options'] = array();
		$this->assertFalse( ZIB_Folders::on() );
		$this->assertSame( array(), ZIB_Folders::left_out() );
		foreach ( array( '0', 'yes', '' ) as $not ) {
			$GLOBALS['zdz_test_options'] = array( 'zib_allfolder_sync' => $not );
			$this->assertFalse( ZIB_Folders::on() );
		}
		$GLOBALS['zdz_test_options'] = array( 'zib_allfolder_sync' => '1' );
		$this->assertTrue( ZIB_Folders::on() );
	}

	/** @dataProvider folders */
	public function test_which_folder_is_read( string $name, string $known, string $why ): void {
		$this->assertSame( $why, ZIB_Folders::folder_exclusion( $name, $known, array( 'privat', 'inbox', 'sent items', 'archive' ) ) );
	}

	public static function folders(): array {
		return array(
			'Inbox'                               => array( 'Inbox', 'inbox', '' ),
			'Inbox by name, and nobody leaves it out' => array( 'Inbox', '', '' ),
			'Sent in another language'            => array( 'Gesendete Elemente', 'sentitems', '' ),
			'Junk'                                => array( 'Junk Email', 'junkemail', '' ),
			'Deleted Items'                       => array( 'Deleted Items', 'deleteditems', '' ),
			'somebody\'s own'                     => array( 'Customers', '', '' ),
			'Outbox'                              => array( 'Postausgang', 'outbox', 'system:outbox' ),
			'Outbox by name'                      => array( ' Outbox ', '', 'system:name' ),
			'a hidden one'                        => array( 'Purges', '', 'system:name' ),
			'on the list, in other letters'       => array( 'PRIVAT', '', 'left-out' ),
			'on the list, one everybody has'      => array( 'Archive', 'archive', 'left-out' ),
		);
	}

	public function test_what_lies_inside_a_folder_that_is_not_read_is_not_read_either(): void {
		$f = static function ( $id, $name, $parent, $known = '' ) { return array( 'id' => $id, 'display_name' => $name, 'parent_ms_id' => $parent, 'well_known' => $known ); };
		$this->assertSame(
			array( 'a' => 'system:syncissues', 'b' => 'system:syncissues', 'c' => 'left-out', 'd' => 'left-out', 'e' => '', 'f' => '', 'g' => '' ),
			ZIB_Folders::reasons( array( $f( 'a', 'Probleme', 'root', 'syncissues' ), $f( 'b', 'Deeper', 'a' ), $f( 'c', 'Private', 'root' ), $f( 'd', '2026', 'c' ), $f( 'e', 'Inbox', 'c', 'inbox' ), $f( 'f', 'Round', 'g' ), $f( 'g', 'And round', 'f' ) ), array( 'private' ) )
		);
	}

	public function test_a_list_of_names_as_people_type_it(): void {
		$this->assertSame( array( 'PRIVATE', 'Old mail', 'Übriges' ), ZIB_Folders::names( array( ' Private ', '', "Old \t mail", 'PRIVATE', 'Übriges', array( 'x' ), null ) ), 'each once, as it was written last' );
		$this->assertCount( 200, ZIB_Folders::names( range( 1, 300 ) ) );
	}

	public function test_the_coarse_label_and_the_drafts(): void {
		$this->assertSame( array( 'inbox', 'sent', 'inbox', 'sent', 'other', 'other' ), array( ZIB_Folders::label( 'inbox', 'x' ), ZIB_Folders::label( 'sentitems', 'x' ), ZIB_Folders::label( '', 'Inbox' ), ZIB_Folders::label( '', 'Sent Items' ), ZIB_Folders::label( 'archive', 'Inbox' ), ZIB_Folders::label( '', 'Customers' ) ) );
		$this->assertSame( array( true, true, false ), array( ZIB_Folders::is_drafts( 'drafts', 'Entwürfe' ), ZIB_Folders::is_drafts( '', 'Drafts' ), ZIB_Folders::is_drafts( 'archive', 'Drafts' ) ) );
	}

	/** Who sent it: by the folder as ever while two are read, by the address as well when all are. */
	public function test_who_sent_a_message_that_was_filed(): void {
		$mail = static function ( $from ) { return array( 'id' => 'M', 'from' => array( 'emailAddress' => array( 'address' => $from ) ) ); };
		$is   = static function ( $from, $label, $place ) use ( $mail ) { return ZIB_Ingest::normalize_graph_message( $mail( $from ), $label, $place, array( 'Alex@Example.com', '' ) )['direction']; };
		$kept = array( 'hash' => 'h', 'name' => 'Customers', 'known' => '', 'label' => 'other', 'drafts' => false );
		$this->assertSame( array( 'out', 'in', 'out', 'in', 'draft', 'in' ), array(
			$is( 'alex@example.com', 'other', $kept ), $is( 'sam@example.com', 'other', $kept ), $is( 'office@example.com', 'sent', $kept ), $is( '', 'other', $kept ),
			$is( 'alex@example.com', 'other', array( 'drafts' => true ) + $kept ), $is( 'alex@example.com', 'inbox', array() ),
		) );
	}

	public function test_junk_and_deleted_mail_never_reach_stock(): void {
		$skip = static function ( ...$a ) { return ZIB_Supplier_Feed::skip_folder( ...$a ); };
		$this->assertSame( array( true, true, true, true ), array( $skip( 'other', 'Junk-E-Mail', 'junkemail' ), $skip( 'other', 'Papierkorb', 'deleteditems' ), $skip( 'other', 'Junk Email', '' ), $skip( 'other', 'Deleted Items' ) ) );
		$this->assertSame( array( false, false, false ), array( $skip( 'inbox', '', '' ), $skip( 'other', 'Junk removal orders', '' ), $skip( 'other', 'Spam', 'archive' ) ) );
	}

	public function test_one_page_of_the_list_of_folders(): void {
		$p = ZIB_Graph::parse_folder_page( array( '@odata.nextLink' => 'N', 'value' => array( array( 'id' => 'a', 'displayName' => 'Archive', 'wellKnownName' => 'Archive', 'childFolderCount' => 2, 'totalItemCount' => 7, 'parentFolderId' => 'r' ), 'broken' ) ) );
		$this->assertSame( array( 'folders' => array( array( 'id' => 'a', 'display_name' => 'Archive', 'parent_ms_id' => 'r', 'well_known' => 'archive', 'child_count' => 2, 'total_items' => 7 ) ), 'next' => 'N' ), $p );
		$this->assertSame( array( 'folders' => array(), 'next' => '' ), ZIB_Graph::parse_folder_page( array() ) );
		$this->assertLessThanOrEqual( 20, count( ZIB_Graph::KNOWN_FOLDERS ), 'Microsoft takes twenty questions in one request' );
	}

	public function test_an_identity_pack_names_the_folders_to_leave_out(): void {
		if ( ! class_exists( 'ZDZ_Identity_Pack' ) ) {
			require_once dirname( __DIR__, 2 ) . '/zorderz/inc/class-zdz-identity-pack.php';
		}
		$GLOBALS['zdz_test_options'] = array();
		$plan = ZIB_Folders::plan_left_out( array( 'inbox.folders_left_out' => array( 'Private', ' private', 2026 ) ) );
		$this->assertSame( array( array( array( 'option' => 'zib_folders_left_out', 'key' => null, 'value' => array( 'private', '2026' ) ) ), array() ), array( $plan['writes'], $plan['refused'] ) );
		foreach ( array( null, true, array( array( 'Private' ) ) ) as $bad ) {
			$plan = ZIB_Folders::plan_left_out( array( 'inbox.folders_left_out' => $bad ) );
			$this->assertSame( array( array(), 1 ), array( $plan['writes'], count( $plan['refused'] ) ) );
		}
		$this->assertSame( array( 'rules' ), ZIB_Folders::register_pack( array() )['inbox-folders']['files'] );
	}
}
