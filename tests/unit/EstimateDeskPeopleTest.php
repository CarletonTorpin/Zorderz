<?php
/**
 * Who may use the Document desk, who sees which document, and who a document is for.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/support/desk-core-doubles.php';

final class EstimateDeskPeopleTest extends TestCase {

	const ADMIN  = 1;
	const SALES  = 2;
	const OTHER  = 3;
	const OFFICE = 4;
	const TECH   = 5;
	const KIOSK  = 6;
	const OWNER  = 7;
	const NOCODE = 8;

	/** @var ZDZ_Test_DeskCore_Store */
	private $store;

	protected function setUp(): void {
		list( $this->store ) = zdz_test_deskcore_start( array(
			self::ADMIN  => array( 'administrator', 'AA', 'Alex' ),
			self::SALES  => array( 'zdz_sales', 'BB', 'Jordan' ),
			self::OTHER  => array( 'zdz_sales', 'CC', 'Casey' ),
			self::OFFICE => array( 'zdz_operator', 'DD', 'Riley' ),
			self::TECH   => array( 'zdz_tech', 'EE', 'Sam' ),
			self::KIOSK  => array( 'zdz_general', 'FF' ),
			self::OWNER  => array( 'zdz_owner', 'GG', 'Blake' ),
			self::NOCODE => array( 'zdz_sales', '' ),
		) );
	}

	protected function tearDown(): void {
		zdz_test_deskcore_end();
	}

	/** A document made by $uid, through the desk itself: its id. */
	private function make( int $uid, array $over = array() ): string {
		$r = zdz_test_deskcore_press( $uid, 'save', $over + array(
			'kind' => 'estimate', 'customer' => array( 'first' => 'Morgan', 'last' => 'Example', 'email' => 'morgan@example.com' ), 'lines' => array( array( 'name' => 'Widget', 'qty' => '1', 'rate' => '100' ) ), 'from_old' => '',
		) );
		$this->assertTrue( $r->ok, $r->getMessage() );
		return (string) $r->data['id'];
	}

	private function sees( int $uid, string $id ): bool {
		$r = zdz_test_deskcore_press( $uid, 'get', array( 'id' => $id ) );
		if ( ! $r->ok ) {
			$this->assertSame( 'That document was not found.', $r->getMessage() );
		}
		return $r->ok;
	}

	private function listed( int $uid, array $post = array() ): array {
		return array_column( zdz_test_deskcore_press( $uid, 'list', $post )->data['docs'], 'id' );
	}

	/* ---- the desk itself ---- */

	public function test_off_means_off_for_everyone(): void {
		$GLOBALS['zdz_test_options']['zest_desk_mode'] = 'off';
		foreach ( array( self::ADMIN, self::OWNER, self::SALES ) as $uid ) {
			$r = zdz_test_deskcore_press( $uid, 'boot' );
			$this->assertSame( array( false, 403 ), array( $r->ok, $r->status ) );
		}
		$this->assertSame( array(), ZEST_Desk::grant( array(), self::SALES ) );
		$this->assertTrue( ZEST_Desk::links_live(), 'links already sent go on' );
	}

	public function test_it_is_off_until_it_is_set_up(): void {
		unset( $GLOBALS['zdz_test_options']['zest_docs_gate_url'] );
		$this->assertFalse( ZEST_Desk::on() );
		$this->assertFalse( ZEST_Desk::set_mode( true ) );
		$this->assertSame( 'off', $GLOBALS['zdz_test_options']['zest_desk_mode'] );
	}

	public function test_without_all_of_its_own_parts_it_cannot_be_turned_on(): void {
		ZEST_Desk::$screens = false;
		$this->assertFalse( ZEST_Desk::on() );
	}

	public function test_the_team_gets_it_and_the_shared_device_never_does(): void {
		foreach ( array( self::ADMIN, self::OWNER, self::OFFICE, self::SALES, self::TECH ) as $uid ) {
			$this->assertTrue( ZEST_Desk::may_use( $uid ), (string) $uid );
		}
		$this->assertFalse( ZEST_Desk::may_use( self::KIOSK ) );
		$this->assertFalse( ZEST_Desk::may_use( 0 ) );
		$this->assertFalse( ZEST_Desk::may_use( 99 ) );
		$this->assertNotContains( 'document-desk', ZEST_Desk::grant( array(), self::KIOSK ) );
		$this->assertContains( 'document-desk', ZEST_Desk::grant( array( 'x' ), self::TECH ) );
	}

	/** Whatever else gives the shared device apps, the desk itself refuses it, also on an administrator's account. */
	public function test_the_desk_itself_refuses_the_shared_device(): void {
		$GLOBALS['zdz_test_filters']['zdz_extra_allowed_apps'] = static function () { return array( 'document-desk' ); };
		$this->assertTrue( ZDZ_Plugin_API::user_can_access_app( self::KIOSK, 'document-desk' ) );
		$this->assertFalse( ZEST_Desk::may_use( self::KIOSK ) );
		$this->assertSame( 403, zdz_test_deskcore_press( self::KIOSK, 'boot' )->status );
		$this->assertTrue( ZEST_Desk::may_use( self::ADMIN ) );
		$GLOBALS['zdz_test_user_caps'][ self::ADMIN ] = array( 'zdz_is_shared_device' );
		zdz_test_deskcore_flush();
		$this->assertFalse( ZEST_Desk::may_use( self::ADMIN ) );
	}

	/** Not even when the site's own list of apps for such accounts names it. */
	public function test_an_account_in_privacy_view_never_gets_it(): void {
		$GLOBALS['zdz_test_filters']['zdz_privacy_view_allowed_apps'] = static function ( $apps ) { return array_merge( (array) $apps, array( 'document-desk' ) ); };
		$GLOBALS['zdz_test_user_meta'][ self::ADMIN ][ ZDZ_Privacy_View::META ] = '1';
		ZDZ_Privacy_View::flush();
		$this->assertTrue( ZDZ_Privacy_View::is_on( self::ADMIN ) );
		$this->assertTrue( ZDZ_Plugin_API::user_can_access_app( self::ADMIN, 'document-desk' ) );
		$this->assertFalse( ZEST_Desk::may_use( self::ADMIN ) );
		$this->assertSame( 403, zdz_test_deskcore_press( self::ADMIN, 'boot' )->status );
	}

	public function test_an_account_in_privacy_view_is_nobody_s_salesperson_and_sees_all_of_nothing(): void {
		$this->assertContains( self::ADMIN, array_column( ZEST_Desk::people_for(), 'uid' ) );
		$this->assertTrue( ZEST_Desk::old_sees_all( self::ADMIN ) );
		$GLOBALS['zdz_test_user_meta'][ self::ADMIN ][ ZDZ_Privacy_View::META ] = '1';
		ZDZ_Privacy_View::flush();
		zdz_test_deskcore_flush();
		$this->assertNotContains( self::ADMIN, array_column( ZEST_Desk::people_for(), 'uid' ) );
		$this->assertFalse( ZEST_Desk::old_sees_all( self::ADMIN ) );
	}

	public function test_a_business_can_take_a_role_off_and_add_none(): void {
		$GLOBALS['zdz_test_filters']['zest_desk_roles'] = static function ( $r ) {
			return array( 'zdz_sales', 'subscriber', 'zdz_general' );
		};
		$this->assertSame( array( 'zdz_sales' ), ZEST_Desk::roles() );
		$this->assertFalse( ZEST_Desk::may_use( self::TECH ) );
	}

	public function test_a_denied_app_stays_denied(): void {
		$GLOBALS['zdz_test_user_meta'][ self::SALES ]['zdz_denied_apps'] = array( 'document-desk' );
		$this->assertFalse( ZEST_Desk::may_use( self::SALES ) );
	}

	/** Signed-in people only, each action by a method that is there: none answers a visitor. */
	public function test_every_action_has_its_own_answer(): void {
		$this->assertCount( 28, ZEST_Desk::ACTIONS );
		$this->assertCount( 9, self::admin_actions() );
		foreach ( ZEST_Desk::ACTIONS as $action => $method ) {
			$this->assertSame( 'zest_desk_' . substr( $method, strlen( 'ajax_' ) ), $action );
			$this->assertTrue( is_callable( array( 'ZEST_Desk', $method ) ), $method );
			$this->assertSame( 403, zdz_test_deskcore_press( 0, substr( $method, strlen( 'ajax_' ) ) )->status, $action );
		}
		$this->assertStringNotContainsString( 'wp_ajax_nopriv', (string) file_get_contents( ( new ReflectionClass( 'ZEST_Desk' ) )->getFileName() ) );
		$this->assertSame( array(), $this->store->ops() );
	}

	public function test_a_request_needs_its_nonce_and_a_person(): void {
		$this->assertSame( 403, zdz_test_deskcore_press( 0, 'boot' )->status );
		ZEST_Desk::$request->nonce_ok = false;
		$this->assertSame( 403, zdz_test_deskcore_press( self::ADMIN, 'boot' )->status );
	}

	/** @dataProvider admin_actions */
	public function test_the_panel_is_for_administrators( string $action ): void {
		foreach ( array( self::SALES, self::OFFICE, self::TECH ) as $uid ) {
			$r = zdz_test_deskcore_press( $uid, $action );
			$this->assertSame( array( false, 403 ), array( $r->ok, $r->status ), $action );
		}
	}

	public static function admin_actions(): array {
		$out = array();
		foreach ( array_keys( ZEST_Desk::ACTIONS ) as $a ) {
			if ( 0 === strpos( $a, 'zest_desk_admin' ) ) {
				$out[ $a ] = array( substr( $a, strlen( 'zest_desk_' ) ) );
			}
		}
		return $out;
	}

	/* ---- who sees what ---- */

	public function test_everyone_sees_what_they_made_and_what_is_for_them(): void {
		$mine = $this->make( self::SALES );
		$for  = $this->make( self::OFFICE, array( 'for_uid' => self::TECH ) );
		$this->assertTrue( $this->sees( self::SALES, $mine ) );
		$this->assertFalse( $this->sees( self::OTHER, $mine ) );
		$this->assertTrue( $this->sees( self::TECH, $for ) );
		$this->assertFalse( $this->sees( self::SALES, $for ) );
		$this->assertSame( array( $for ), $this->listed( self::TECH ) );
		$this->assertSame( array( $mine ), $this->listed( self::SALES ) );
		$this->assertSame( array(), $this->listed( self::OTHER ) );
	}

	public function test_administrators_owners_and_the_office_see_everything(): void {
		$id = $this->make( self::SALES );
		foreach ( array( self::ADMIN, self::OWNER, self::OFFICE ) as $uid ) {
			$this->assertTrue( ZEST_Desk::sees_all( $uid ) );
			$this->assertTrue( $this->sees( $uid, $id ) );
			$this->assertSame( array( $id ), $this->listed( $uid ) );
		}
	}

	public function test_the_business_may_let_a_role_see_everything(): void {
		$id = $this->make( self::SALES );
		$GLOBALS['zdz_test_options']['zest_desk_see_all_roles'] = array( 'zdz_sales', 'subscriber' );
		$this->assertSame( array( 'zdz_sales' ), ZEST_Desk::see_all_roles() );
		$this->assertTrue( $this->sees( self::OTHER, $id ) );
		$this->assertFalse( $this->sees( self::TECH, $id ) );
	}

	public function test_mine_narrows_the_list_of_those_who_see_all(): void {
		$this->make( self::SALES );
		$own = $this->make( self::OFFICE );
		$this->assertSame( array( $own ), $this->listed( self::OFFICE, array( 'mine' => 1 ) ) );
		$this->assertCount( 2, $this->listed( self::OFFICE ) );
	}

	/** The store cannot tell whom a document is for, so the desk reads its pages itself, and "Load more" goes on. */
	public function test_a_long_store_is_read_through_for_someone_who_sees_their_own(): void {
		$one = $this->make( self::OFFICE, array( 'for_uid' => self::TECH ) );
		$row = $this->store->docs[ $one ];
		for ( $i = 0; $i < 230; $i++ ) {
			$id = $this->store->id( 'd' );
			$this->store->docs[ $id ] = array( 'id' => $id, 'updated_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 60 + $i ), 'label' => ZEST_Docs_Gate::seal( array( 'name' => 'Riley Example', 'email' => '', 'from_old' => array( 'k' => 'n' ) ) ) ) + $row;
		}
		$r = zdz_test_deskcore_press( self::TECH, 'list' );
		$this->assertSame( array( $one ), array_column( $r->data['docs'], 'id' ) );
		$this->assertNull( $r->data['next'] );
		$this->assertCount( 2, array_filter( $this->store->ops(), static function ( $o ) { return 'doc.list' === $o; } ) );
	}

	public function test_a_document_this_site_cannot_open_says_so_to_who_may_see_it(): void {
		$id = $this->make( self::SALES );
		$this->store->body[ $id ] = 's1:' . base64_encode( str_repeat( 'x', 90 ) );
		$this->assertStringContainsString( 'sealing key', zdz_test_deskcore_press( self::SALES, 'get', array( 'id' => $id ) )->getMessage() );
		$this->assertFalse( $this->sees( self::OTHER, $id ) );
	}

	public function test_an_id_that_is_none_never_reaches_the_store(): void {
		foreach ( array( '', 'd_short', '../x', 'p_aaaaaaaaaaaaaaaaaaaa', "d_aaaaaaaaaaaaaaaaaaaa\n1" ) as $id ) {
			$this->assertFalse( $this->sees( self::ADMIN, $id ) );
		}
		$this->assertNotContains( 'doc.get', $this->store->ops() );
	}

	/* ---- made from an estimate of the billing system ---- */

	/** A document that carries no answer to "what was it made from" reads as one the app cannot name. */
	public function test_a_document_of_unknown_origin_is_its_maker_s_and_whose_it_is(): void {
		$GLOBALS['zdz_test_options']['zest_desk_see_all_roles'] = array( 'zdz_sales' );
		$id   = $this->make( self::SALES, array( 'for_uid' => self::TECH ) );
		$body = $this->store->opened( $id );
		$this->assertSame( array( 'kind' => 'none' ), $body['from_old'] );
		$this->assertSame( array( 'k' => 'n' ), $this->store->label( $id )['from_old'] );
		$this->assertTrue( $this->sees( self::OTHER, $id ) );
		unset( $body['from_old'] );
		$label = $this->store->label( $id );
		unset( $label['from_old'] );
		$this->store->body[ $id ]          = ZEST_Docs_Gate::seal( $body );
		$this->store->docs[ $id ]['label'] = ZEST_Docs_Gate::seal( $label );
		$this->assertTrue( $this->sees( self::SALES, $id ) );
		$this->assertTrue( $this->sees( self::TECH, $id ) );
		$this->assertTrue( $this->sees( self::OFFICE, $id ) );
		$this->assertFalse( $this->sees( self::OTHER, $id ), 'seeing every desk document is not enough' );
		$this->assertSame( array(), $this->listed( self::OTHER ) );
	}

	public function test_one_made_from_an_estimate_follows_that_estimate(): void {
		$GLOBALS['zdz_test_options']['zest_desk_see_all_roles'] = array( 'zdz_sales' );
		$GLOBALS['wpdb']->estimate( array( 'created_by' => self::SALES ) );
		$id = $this->make( self::SALES, array( 'from_fb' => '1001' ) );
		$this->assertSame( array( 'kind' => 'estimate', 'id' => '501' ), $this->store->opened( $id )['from_old'] );
		$this->assertSame( array( 'k' => 'e', 'id' => '501' ), $this->store->label( $id )['from_old'] );
		$this->assertTrue( $this->sees( self::OFFICE, $id ) );
		$this->assertFalse( $this->sees( self::OTHER, $id ) );
	}

	/** A record of the billing system's own document is told by its number; where nothing can read it, nobody sees it. */
	public function test_a_linked_record_is_never_shown_as_a_desk_document(): void {
		$id = $this->make( self::SALES );
		$this->store->docs[ $id ]['number'] = 'DESK-E-1301-ABCD';
		$this->assertFalse( $this->sees( self::SALES, $id ) );
		$this->assertFalse( $this->sees( self::ADMIN, $id ) );
		$this->assertSame( array(), $this->listed( self::ADMIN ) );
	}

	/* ---- who it is for ---- */

	public function test_the_list_of_people_leaves_out_who_cannot_be_credited(): void {
		$codes = array_column( ZEST_Desk::people_for(), 'initials', 'uid' );
		$this->assertSame( array( self::ADMIN, self::OWNER, self::OTHER, self::SALES, self::OFFICE, self::TECH ), array_keys( $codes ), 'by name' );
		$this->assertArrayNotHasKey( self::KIOSK, $codes );
		$this->assertArrayNotHasKey( self::NOCODE, $codes );
		$was = $GLOBALS['zdz_test_options']['zdz_document_conventions'] ?? null;
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = array( 'initials' => array( 'parse' => array( 'reserved_tokens' => array( 'QX' ) ) ) );
		$GLOBALS['zdz_test_user_meta'][ self::OTHER ]['zdz_user_initials'] = 'QX';
		ZDZ_Doc_Conventions::flush();
		ZEST_Salesperson::flush();
		$left = array_column( ZEST_Desk::people_for(), 'uid' );
		$GLOBALS['zdz_test_options']['zdz_document_conventions'] = $was;
		if ( null === $was ) {
			unset( $GLOBALS['zdz_test_options']['zdz_document_conventions'] );
		}
		ZDZ_Doc_Conventions::flush();
		$this->assertNotContains( self::OTHER, $left, 'a word the business reserved itself is nobody' );
	}

	/** One person, no salesperson code: nobody is asked whom anything is for, and everything the desk does works. */
	public function test_a_one_person_shop(): void {
		list( $store, , $mails ) = zdz_test_deskcore_start( array( self::ADMIN => array( 'administrator', '', 'Alex' ) ) );
		$press = static function ( string $action, array $post = array() ): ZDZ_Test_DeskCore_Reply { return zdz_test_deskcore_press( self::ADMIN, $action, $post ); };
		$b     = $press( 'boot' )->data;
		$this->assertSame( array( array(), 0, array(), '' ), array( $b['people'], $b['me_for'], $b['codes'], $b['me']['initials'] ), 'the screens have nobody to offer' );

		$post = array( 'kind' => 'estimate', 'customer' => array( 'first' => 'Morgan', 'last' => 'Example', 'email' => 'morgan@example.com' ), 'lines' => array( array( 'name' => 'Widget', 'qty' => '2', 'rate' => '100' ) ), 'from_old' => '' );
		$est  = $press( 'save', $post );
		$this->assertTrue( $est->ok, $est->getMessage() );
		$this->assertNull( $est->data['for'] );
		$this->assertArrayNotHasKey( 'for', $store->opened( $est->data['id'] ) );
		$this->assertArrayNotHasKey( 'for', $store->label( $est->data['id'] ) );
		$doc = $press( 'get', array( 'id' => $est->data['id'] ) )->data['doc'];
		$this->assertSame( array( 'uid' => self::ADMIN, 'name' => 'Alex', 'initials' => '', 'how' => 'maker' ), $doc['salesperson'], 'its maker counts, by name' );
		$this->assertTrue( $doc['editable'] );
		$this->assertTrue( $press( 'save', array( 'id' => $est->data['id'], 'base_version' => 1, 'reference' => 'the blue ones' ) + $post )->ok, 'and can change it' );

		$this->assertTrue( $press( 'email', array( 'id' => $est->data['id'], 'to' => 'morgan@example.com' ) )->ok );
		$this->assertStringContainsString( 'Sent by Alex.', $mails->sent[0]['html'] );

		$inv = $press( 'save', array( 'kind' => 'invoice', 'from_id' => $est->data['id'] ) + $post );
		$this->assertTrue( $inv->ok, $inv->getMessage() );
		$paid = $press( 'pay', array( 'id' => $inv->data['id'], 'amount' => '50', 'method' => 'cash', 'paid_on' => wp_date( 'Y-m-d' ), 'pay_id_new' => 'p_aaaaaaaaaaaaaaaaaaaa' ) );
		$this->assertTrue( $paid->ok, $paid->getMessage() );
		$this->assertSame( array( '50.00', '150.00' ), array( $paid->data['doc']['totals']['paid'], $paid->data['doc']['totals']['due'] ) );

		$rows = array_column( $press( 'list' )->data['docs'], null, 'id' );
		$this->assertEqualsCanonicalizing( array( $est->data['id'], $inv->data['id'] ), array_keys( $rows ) );
		$this->assertSame( array( 'Alex', 'Morgan Example' ), array( $rows[ $inv->data['id'] ]['salesperson']['name'], $rows[ $inv->data['id'] ]['customer'] ) );
	}

	/** The same for a team in which nobody has a code; from the first one on, today's rule. */
	public function test_a_team_without_codes_and_the_first_code(): void {
		foreach ( array_keys( $GLOBALS['zdz_test_user_roles'] ) as $uid ) {
			unset( $GLOBALS['zdz_test_user_meta'][ $uid ]['zdz_user_initials'] );
		}
		zdz_test_deskcore_flush();
		$this->assertFalse( ZEST_Desk::uses_codes() );
		$post = array( 'kind' => 'estimate', 'customer' => array( 'last' => 'Example' ), 'lines' => array( array( 'name' => 'Widget', 'rate' => '5' ) ), 'from_old' => '' );
		$old  = zdz_test_deskcore_press( self::SALES, 'save', $post + array( 'for_uid' => self::OTHER ) );
		$this->assertTrue( $old->ok, 'what an open page still sends is not read, and refuses nothing' );
		$this->assertArrayNotHasKey( 'for', $this->store->opened( $old->data['id'] ) );
		$this->assertTrue( $this->sees( self::SALES, $old->data['id'] ) );
		$this->assertTrue( $this->sees( self::OFFICE, $old->data['id'] ) );
		$this->assertFalse( $this->sees( self::OTHER, $old->data['id'] ), 'everyone still sees their own' );
		$no = zdz_test_deskcore_press( self::ADMIN, 'admin_set_for', array( 'id' => $old->data['id'], 'uid' => self::OTHER ) );
		$this->assertSame( array( 'for_invalid', array() ), array( $no->code(), $no->data['people'] ), 'nobody can be chosen' );

		$GLOBALS['zdz_test_user_meta'][ self::OTHER ]['zdz_user_initials'] = 'CC';
		zdz_test_deskcore_flush();
		$this->assertTrue( ZEST_Desk::uses_codes() );
		$this->assertSame( array( self::OTHER ), array_column( ZEST_Desk::people_for(), 'uid' ) );
		$this->assertSame( 'for_required', zdz_test_deskcore_press( self::SALES, 'save', $post )->code() );
		$this->assertTrue( zdz_test_deskcore_press( self::SALES, 'save', $post + array( 'for_uid' => self::OTHER ) )->ok );
		$seen = zdz_test_deskcore_press( self::SALES, 'get', array( 'id' => $old->data['id'] ) )->data['doc'];
		$this->assertSame( array( null, 'Jordan' ), array( $seen['salesperson'], $seen['for_implied']['name'] ), 'one made before still counts for its maker, who has no code to be credited by' );
	}

	/** Codes on accounts that can be nobody's salesperson are no codes; and a list that cannot be read is not an empty one. */
	public function test_when_nobody_has_a_code(): void {
		foreach ( array_keys( $GLOBALS['zdz_test_user_roles'] ) as $uid ) {
			unset( $GLOBALS['zdz_test_user_meta'][ $uid ]['zdz_user_initials'] );
		}
		$GLOBALS['zdz_test_user_meta'][ self::KIOSK ]['zdz_user_initials'] = 'FF';
		zdz_test_deskcore_flush();
		$this->assertSame( array( false, array() ), array( ZEST_Desk::uses_codes(), ZEST_Desk::people_for() ), 'the code of a shared device is nobody' );
		unset( $GLOBALS['zdz_test_user_meta'][ self::KIOSK ]['zdz_user_initials'] );
		$GLOBALS['zdz_test_users']   = array();
		$GLOBALS['wpdb']->last_error = 'another query of this request failed';
		zdz_test_deskcore_flush();
		$this->assertFalse( ZEST_Desk::uses_codes(), 'what failed before says nothing about the list' );
		$this->assertSame( 'another query of this request failed', $GLOBALS['wpdb']->last_error, 'and is left as it was' );
		$GLOBALS['wpdb'] = new class() {   // reading the list itself fails
			public function __get( string $k ) { return 'last_error' === $k ? 'the table could not be read' : null; }
			public function __set( string $k, $v ): void {}
		};
		zdz_test_deskcore_flush();
		$this->assertTrue( ZEST_Desk::uses_codes() );
	}

	/** Whoever sends a document on asks for the person by name; where codes are in use, only the list names people. */
	public function test_a_person_without_a_code(): void {
		$this->assertNull( ZEST_Desk::without_code( self::SALES ) );
		foreach ( array_keys( $GLOBALS['zdz_test_user_roles'] ) as $uid ) {
			unset( $GLOBALS['zdz_test_user_meta'][ $uid ]['zdz_user_initials'] );
		}
		zdz_test_deskcore_flush();
		$this->assertSame( array( 'uid' => self::SALES, 'name' => 'Jordan', 'initials' => '', 'paren' => '' ), ZEST_Desk::without_code( self::SALES ) );
		$GLOBALS['zdz_test_user_meta'][ self::ADMIN ][ ZDZ_Privacy_View::META ] = '1';
		ZDZ_Privacy_View::flush();
		zdz_test_deskcore_flush();
		foreach ( array( 0, 99, self::KIOSK, self::ADMIN ) as $nobody ) {
			$this->assertNull( ZEST_Desk::without_code( $nobody ), (string) $nobody );
		}
	}

	public function test_a_new_document_is_for_its_maker_unless_someone_is_chosen(): void {
		$this->assertSame( array( 'uid' => self::SALES ), $this->store->opened( $this->make( self::SALES ) )['for'] );
		$r = zdz_test_deskcore_press( self::NOCODE, 'save', array( 'kind' => 'estimate', 'customer' => array( 'last' => 'Example' ), 'lines' => array( array( 'name' => 'Widget', 'rate' => '5' ) ) ) );
		$this->assertSame( 'for_required', $r->code() );
		foreach ( array( (string) self::NOCODE, (string) self::KIOSK, '99', 'x', '-3' ) as $bad ) {
			$r = zdz_test_deskcore_press( self::SALES, 'save', array( 'kind' => 'estimate', 'customer' => array( 'last' => 'Example' ), 'lines' => array( array( 'name' => 'Widget', 'rate' => '5' ) ), 'for_uid' => $bad ) );
			$this->assertSame( 'for_invalid', $r->code(), $bad );
			$this->assertNotEmpty( $r->data['people'] );
		}
	}

	public function test_only_who_may_see_the_estimate_hands_its_document_on(): void {
		$GLOBALS['wpdb']->estimate( array( 'created_by' => self::SALES ) );
		$id   = $this->make( self::SALES, array( 'from_fb' => '1001', 'for_uid' => self::TECH ) );
		$body = $this->store->opened( $id );
		$this->store->docs[ $id ]['created_by'] = self::TECH;   // now its maker too: they may edit it, and still not hand it on
		$edit = array( 'id' => $id, 'base_version' => 1, 'customer' => $body['customer'], 'lines' => array( array( 'name' => 'Widget', 'rate' => '5' ) ), 'for_uid' => self::OTHER, 'for_seen' => self::TECH );
		$this->assertSame( 'for_not_yours', zdz_test_deskcore_press( self::TECH, 'save', $edit )->code() );
		$this->assertSame( 1, $this->store->docs[ $id ]['version'] );
		$this->assertTrue( zdz_test_deskcore_press( self::OFFICE, 'save', $edit )->ok );
		$this->assertSame( array( 'uid' => self::OTHER ), $this->store->opened( $id )['for'] );
	}

	public function test_nor_by_way_of_an_invoice_made_from_it(): void {
		$GLOBALS['wpdb']->estimate( array( 'created_by' => self::SALES ) );
		$id   = $this->make( self::SALES, array( 'from_fb' => '1001', 'for_uid' => self::TECH ) );
		$post = array( 'kind' => 'invoice', 'from_id' => $id, 'customer' => array( 'last' => 'Example' ), 'lines' => array( array( 'name' => 'Widget', 'rate' => '5' ) ) );
		$this->assertSame( 'for_not_yours', zdz_test_deskcore_press( self::TECH, 'save', $post + array( 'for_uid' => self::OTHER ) )->code() );
		$this->assertCount( 1, $this->store->docs );
		$this->assertTrue( zdz_test_deskcore_press( self::TECH, 'save', $post + array( 'for_uid' => self::TECH ) )->ok, 'their own they may bill' );
	}

	public function test_boot_answers_what_the_screen_needs(): void {
		$b = zdz_test_deskcore_press( self::SALES, 'boot' )->data;
		$this->assertSame( array( 'id' => self::SALES, 'name' => 'Jordan', 'initials' => 'BB', 'admin' => false, 'sees_all' => false ), $b['me'] );
		$this->assertSame( self::SALES, $b['me_for'] );
		$this->assertSame( array( 'AA', 'BB', 'CC', 'DD', 'EE', 'FF', 'GG' ), $b['codes'] );
		$this->assertSame( array( 'name' => 'Example Co', 'lines' => array( '555-0100' ) ), $b['business'] );
		$this->assertSame( array( false, false ), array( $b['billing']['connected'], $b['temporary'] ), 'no billing system: the numbers are the numbers' );
		$this->assertSame( array( 'card', 'check', 'cash', 'transfer' ), array_column( $b['pay_methods'], 'key' ) );
		$this->assertSame( array( 'key', 'label', 'number' ), array_keys( $b['pay_methods'][0] ) );
		$this->assertSame( 'Due upon completion', $b['terms_default'] );
		$this->assertSame( 0, zdz_test_deskcore_press( self::NOCODE, 'boot' )->data['me_for'] );
	}

	/* ── the desk's invoices on Estimates' own list ──────────────────── */

	public function test_the_invoices_for_another_list_are_the_ones_this_person_sees_here(): void {
		$GLOBALS['zdz_test_options'][ ZEST_Desk::SINCE ] = '2026-01-01T00:00:00Z';
		$inv  = array( 'kind' => 'invoice', 'due' => '' );
		$mine = $this->make( self::SALES, $inv );
		$else = $this->make( self::OTHER, $inv + array( 'lines' => array( array( 'name' => 'Lamp', 'qty' => '3', 'rate' => '1500' ) ) ) );
		$this->make( self::SALES );   // an estimate is none
		$r = ZEST_Desk::invoices_for( self::ADMIN );
		$this->assertSame( array( 'read', false, 0 ), array( $r['state'], $r['more'], $r['unchecked'] ) );
		$by = array_column( $r['rows'], null, 'id' );
		$this->assertEqualsCanonicalizing( array( $mine, $else ), array_keys( $by ) );
		$this->assertSame( array( 'Morgan Example', 'CC', 450000, 0, 450000, false, '', 0 ), array( $by[ $else ]['customer'], $by[ $else ]['sp'], $by[ $else ]['total'], $by[ $else ]['paid'], $by[ $else ]['owed'], $by[ $else ]['sent'], $by[ $else ]['fb_id'], $by[ $else ]['fb_at'] ) );
		$this->assertSame( array( $mine ), array_column( ZEST_Desk::invoices_for( self::SALES )['rows'], 'id' ), 'somebody else\'s is not there for a salesperson' );

		zdz_test_deskcore_press( self::SALES, 'pay', array( 'id' => $mine, 'amount' => '40', 'method' => 'cash', 'paid_on' => gmdate( 'Y-m-d' ) ) );
		$paid = array_column( ZEST_Desk::invoices_for( self::ADMIN )['rows'], null, 'id' )[ $mine ];
		$this->assertSame( array( 4000, 6000, true ), array( $paid['paid'], $paid['owed'], $paid['sent'] ), 'one with a payment on it is no draft' );
		zdz_test_deskcore_press( self::OTHER, 'void', array( 'id' => $else ) );
		$this->assertSame( array( $mine ), array_column( ZEST_Desk::invoices_for( self::ADMIN )['rows'], 'id' ), 'a void one owes nothing' );
	}

	public function test_a_list_without_the_desk_says_why(): void {
		unset( $GLOBALS['zdz_test_options'][ ZEST_Desk::SINCE ] );
		$this->assertSame( 'none', ZEST_Desk::invoices_for( self::ADMIN )['state'], 'the desk was never on' );
		$GLOBALS['zdz_test_options'][ ZEST_Desk::SINCE ] = '2026-01-01T00:00:00Z';
		$this->assertSame( 'closed', ZEST_Desk::invoices_for( self::KIOSK )['state'] );
		$this->make( self::SALES, array( 'kind' => 'invoice' ) );
		$this->store->wrong['doc.list'] = array( 'down', 'down', 'down' );
		$r = ZEST_Desk::invoices_for( self::ADMIN );
		$this->assertSame( array( 'unread', array() ), array( $r['state'], $r['rows'] ) );
	}

	/** NA is "not applicable" on paperwork until somebody has it as their code; the profile says so where the code is typed. */
	public function test_a_code_that_is_also_a_word_is_said_where_it_is_typed(): void {
		require_once dirname( __DIR__, 2 ) . '/zorderz-apps/apps/estimate/includes/class-zest-admin.php';
		$this->assertStringContainsString( 'NA is also a word on paperwork', ZEST_Admin::reserved_note( ' na ' ) );
		$this->assertSame( array( '', '' ), array( ZEST_Admin::reserved_note( 'AB' ), ZEST_Admin::reserved_note( '' ) ) );
	}
}
