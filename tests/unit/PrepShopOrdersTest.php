<?php
/**
 * Orders the shop sends: who may send one, who it goes to, and that it is nobody's to cut until it is taken. The requests are
 * run as people make them; the orders, assignments and notices are read back from a real database.
 *
 *   - until an administrator names people (or an Identity Pack names roles) only managers make an order;
 *   - a sent order waits: in the list of whoever takes shop orders and of the person who sent it, in no other list, in no
 *     count, not to be cut, planned by others or assigned past the person who takes it;
 *   - its notice goes to whoever takes shop orders, never to the sender, names no order, and clears itself when the order
 *     stops waiting, whichever way;
 *   - it is taken once, taken back only by its sender and only while it waits; a removed one never comes back;
 *   - a price posted with it is dropped; a row cut before it was entered is counted and not planned again;
 *   - an order read from a photo is refused until somebody says they compared the rows with the photo.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-shop-doubles.php';

final class PrepShopOrdersTest extends ZPrepSh_Case {

	const EVERYONE = array( self::ALEX, self::JORDAN, self::SAM, self::RILEY, self::DEVICE, self::CASEY, self::ACCOUNT, self::ROBIN );

	private static function who( callable $says ): array {
		return array_values( array_filter( self::EVERYONE, $says ) );
	}

	public function test_nobody_is_named_until_somebody_names_them(): void {
		$may = static function ( $uid ) { return ZPREP_Photo_Order::can_make( $uid ); };
		$this->assertSame( array( self::ALEX, self::CASEY, self::ROBIN ), self::who( $may ), 'as Core ships: managers alone' );
		$this->assertSame( array(), ZPREP_Photo_Order::people() );
		$this->assertFalse( ZPREP_Photo_Order::people_saved() );
		$this->assertSame( 0, ZPREP_Photo_Order::router_id() );
		$this->assertSame( 'the office', ZPREP_Photo_Order::router_name() );

		// Named, but only someone with Prep of their own may; the shared device and the account in Privacy View never.
		$this->lets( array( self::JORDAN, self::RILEY, self::DEVICE, self::ACCOUNT ), self::SAM );
		$this->assertSame( array( self::ALEX, self::JORDAN, self::CASEY, self::ROBIN ), self::who( $may ) );
		$this->assertSame( array( self::JORDAN ), self::who( static function ( $uid ) { return ZPREP_Photo_Order::sends_to_router( $uid ); } ), 'a manager\'s own order needs nobody\'s yes' );
		$this->assertSame( array( self::ALEX, self::SAM, self::CASEY, self::ROBIN ), self::who( static function ( $uid ) { return ZPREP_Photo_Order::takes_orders( $uid ); } ) );
		$this->assertSame( 'Sam', ZPREP_Photo_Order::router_name() );

		// Someone who may no longer be named counts as nobody: any manager then.
		$GLOBALS['zdz_test_user_meta'][ self::SAM ]['zdz_allowed_apps'] = array();
		$this->assertSame( array(), ZPREP_Photo_Order::routers() );
		$this->assertFalse( ZPREP_Photo_Order::takes_orders( self::SAM ) );
	}

	public function test_an_identity_pack_names_roles_until_people_are_named(): void {
		$GLOBALS['zdz_test_user_roles'][ self::SAM ] = array( 'zdz_operator' );
		$this->people();
		$pack = array( 'org' => array( 'prep' => array( 'shop_orders' => array( 'to_role' => 'zdz_operator', 'from_roles' => array( 'zdz_tech', 'zdz_general', 'no_such_role', 7 ) ) ) ) );
		$was  = ZPREP_Shop_Admin::pack_snapshot( $pack );
		$this->assertCount( 1, ZPREP_Shop_Admin::pack_preview( $pack ) );
		ZPREP_Shop_Admin::pack_apply( $pack );
		$this->assertSame( array( 'to' => 'zdz_operator', 'from' => array( 'zdz_tech' ) ), ZPREP_Photo_Order::roles(), 'the platform\'s own roles, never the shared device\'s' );
		$this->assertSame( array( self::JORDAN, self::RILEY ), ZPREP_Photo_Order::people() );
		$this->assertTrue( ZPREP_Photo_Order::can_make( self::JORDAN ) );
		$this->assertFalse( ZPREP_Photo_Order::can_make( self::RILEY ), 'the role, but not Prep' );
		$this->assertSame( array( self::SAM ), ZPREP_Photo_Order::routers() );

		// What an administrator saves stands over the roles, "any manager" and "nobody" too.
		$this->lets( array(), 0 );
		$this->assertSame( array(), ZPREP_Photo_Order::people() );
		$this->assertSame( array(), ZPREP_Photo_Order::routers() );
		unset( $GLOBALS['zdz_test_options'][ ZPREP_Photo_Order::OPT_PEOPLE ], $GLOBALS['zdz_test_options'][ ZPREP_Photo_Order::OPT_ROUTER ] );

		// Reverting the pack puts back "not set at all"; a pack that says nothing of it changes nothing.
		ZPREP_Shop_Admin::pack_restore( $was );
		$this->assertArrayNotHasKey( ZPREP_Photo_Order::OPT_ROLES, $GLOBALS['zdz_test_options'] );
		$this->assertSame( array( array(), array(), array() ), array( ZPREP_Shop_Admin::pack_preview( array( 'org' => array() ) ), ZPREP_Shop_Admin::pack_apply( array() ), ZPREP_Shop_Admin::pack_snapshot( array() ) ) );
	}

	public function test_a_sent_order_waits_and_only_the_right_people_see_it(): void {
		$this->lets( array( self::JORDAN ), self::SAM );
		$card = $this->sent( self::JORDAN, array( 'pieces' => array( self::piece( 6, 20, 15, '12.50' ) ) ) );
		$this->assertSame( array( 'asked', true, 'Jordan', 'Sam', 'INT-GEN-' . gmdate( 'y' ) . '-001' ), array( $card['status'], $card['asked'], $card['sent_by_name'], $card['sent_to_name'], $card['ref_code'] ) );
		$row = ZPREP_Remakes::get( $card['remake_id'] );
		$this->assertSame( '', json_decode( $row['measurements'], true )[0]['sell_each'], 'what a piece would sell for is the office\'s figure: one posted is dropped' );

		$this->assertSame( array(), ZPREP_Remakes::list_open_internal(), 'in no cutting list' );
		$see = array();
		foreach ( self::EVERYONE as $uid ) {
			if ( in_array( $card['job_key'], $this->listed( $uid ), true ) ) {
				$see[] = $uid;
			}
		}
		$this->assertSame( array( self::ALEX, self::JORDAN, self::SAM, self::CASEY, self::ROBIN ), $see, 'managers, the person it goes to, the person who sent it' );
		$this->assertSame( array( 'to_cut' => 0, 'this_week' => 0, 'possible' => 0 ), ZPREP_Queue_Counts::counts_from( array( 'configured' => true, 'jobs' => ZPREP_Dashboard::shop_jobs_for( self::SAM )['top'] ), time() ), 'and in no count' );

		// Nobody works it yet: not its sender, not the person it goes to, assigned or not.
		foreach ( array( self::JORDAN, self::SAM, self::RILEY, self::DEVICE ) as $uid ) {
			$this->assertFalse( ZPREP_Dashboard::can_work_remake( $uid, $card['remake_id'] ), "user {$uid}" );
		}
		$cut = $this->ask( 'ajax_remake_mark_cut', self::ALEX, array( 'remake_id' => $card['remake_id'] ) );
		$this->assertSame( array( false, 409 ), array( $cut[0], $cut[1] ), 'a manager takes it first' );
		$this->assertFalse( ZPREP_Remakes::set_status( $card['remake_id'], 'open' ) );
		$this->assertFalse( ZPREP_Remakes::set_status( $card['remake_id'], 'cut' ) );
		$a = ZPREP_Assignments::create( self::ALEX, self::JORDAN, $card['job_key'], 'Jig covers' );
		$this->assertSame( 'zprep_assign_waiting', $a->get_error_code(), 'and an ordinary assignment does not go round that' );
		$this->assertSame( 'asked', $this->status( $card ) );
	}

	public function test_the_notice_goes_to_whoever_takes_orders_and_names_no_order(): void {
		$this->lets( array( self::JORDAN ), 0 );
		$card = $this->sent( self::JORDAN, array( 'customer_label' => 'Alex Example', 'for_whom' => 'Alex Example' ) );
		$id   = $card['remake_id'];
		$this->assertSame( array( self::ALEX, self::CASEY, self::ROBIN ), array_column( $this->bell(), 0 ), 'with nobody named, the managers; never the shared device or the account in Privacy View' );
		$this->assertSame( 'Jordan sent order ' . $card['ref_code'] . ': 6 pieces. Cut it or give it to someone in Prep.', $this->bell()[0][2] );
		foreach ( $this->db->get_results( 'SELECT * FROM wp_zdz_notifications', ARRAY_A ) as $n ) {
			$this->assertStringNotContainsString( 'Example', json_encode( $n ), 'an order\'s name may be a customer\'s' );
		}

		// Read or unread, taken by one of them: gone for all.
		$this->assertTrue( $this->ask( array( 'ZPREP_Shop_Desk', 'ajax_accept' ), self::CASEY, array( 'remake_id' => $id ) )[0] );
		$this->assertSame( array(), $this->bell() );
		$this->assertArrayNotHasKey( $id, $GLOBALS['zdz_test_options'][ ZPREP_Shop_Notice::OPT_SENT ] );

		// Somebody named: them alone. It clears for the person it went to even after the setting changed.
		$this->lets( array( self::JORDAN ), self::ROBIN );
		$two = $this->sent( self::JORDAN );
		$this->assertSame( array( self::ROBIN ), array_column( $this->bell(), 0 ) );
		$this->lets( array( self::JORDAN ), self::ALEX );
		ZPREP_Shop_Notice::clear( $two['remake_id'] );
		$this->assertSame( array(), $this->bell() );

		// The person it goes to never rings themselves.
		$this->lets( array( self::JORDAN ), self::JORDAN );
		$this->sent( self::JORDAN );
		$this->assertSame( array(), $this->bell() );
	}

	/** Core gives a role in the field no bell at all. Being named to take shop orders opens it for these notices, and only these. */
	public function test_the_person_named_is_told_whatever_their_role(): void {
		$this->lets( array( self::JORDAN ), self::SAM );
		$this->sent( self::JORDAN );
		$this->assertSame( array(), $this->bell(), 'without the grant their role hears of nothing' );
		$GLOBALS['zdz_test_filters']['zdz_alert_role_category_grants'] = array( 'ZPREP_Shop_Notice', 'grants' );
		$card = $this->sent( self::JORDAN );
		$this->assertSame( array( self::SAM ), array_column( $this->bell(), 0 ) );
		$GLOBALS['zdz_test_options'][ ZDZ_Alert_Router::OPT_ROLE_CATEGORY_GRANTS ] = array();   // the business opened nothing itself
		$this->assertSame( array( 'zdz_tech' => array( ZPREP_Shop_Notice::CATEGORY => array( 'in_app', 'push' ) ) ), ZDZ_Alert_Router::role_category_grants(), 'no other kind of notice is opened to the role' );
		$this->assertSame( array( 'in_app', 'push' ), ZDZ_Alert_Router::get_instance()->resolve_channels( ZPREP_Shop_Notice::TYPE, self::SAM ) );
		$GLOBALS['zdz_test_user_meta'][ self::SAM ]['zdz_alert_prefs'] = array( ZPREP_Shop_Notice::TYPE => array() );
		$this->assertSame( array(), ZDZ_Alert_Router::get_instance()->resolve_channels( ZPREP_Shop_Notice::TYPE, self::SAM ), 'what they switched off stays off' );
		$this->assertTrue( $this->ask( array( 'ZPREP_Shop_Desk', 'ajax_accept' ), self::SAM, array( 'remake_id' => $card['remake_id'] ) )[0] );

		// What the business grants stays as it is; nobody named, nothing is added.
		$this->assertSame( array( 'zdz_tech' => array( 'jobs' => array( 'in_app' ), ZPREP_Shop_Notice::CATEGORY => array( 'in_app', 'push' ) ), 'zdz_mfg' => array( 'jobs' => array( 'push' ) ) ), ZPREP_Shop_Notice::grants( array( 'zdz_tech' => array( 'jobs' => array( 'in_app' ) ), 'zdz_mfg' => array( 'jobs' => array( 'push' ) ) ) ) );
		$this->lets( array( self::JORDAN ), 0 );
		$this->assertSame( array(), ZPREP_Shop_Notice::grants( null ) );
	}

	public function test_an_order_is_taken_once_to_cut_or_to_give(): void {
		$this->lets( array( self::JORDAN ), self::SAM );
		$take = array( 'ZPREP_Shop_Desk', 'ajax_accept' );
		$mine = $this->sent( self::JORDAN );
		foreach ( array( self::JORDAN, self::RILEY, self::DEVICE ) as $uid ) {
			$this->assertSame( array( false, 403 ), array_slice( $this->ask( $take, $uid, array( 'remake_id' => $mine['remake_id'] ) ), 0, 2 ), "user {$uid}" );
		}
		$got = $this->ask( $take, self::SAM, array( 'remake_id' => $mine['remake_id'] ) );
		$this->assertTrue( $got[0] );
		$this->assertSame( array( 'open', self::SAM, 'Sam', false ), array( $got[2]['remake']['status'], $got[2]['remake']['assignee_id'], $got[2]['remake']['assignee_name'], $got[2]['remake']['asked'] ), 'the person it goes to may assign THIS order, a manager or not' );
		$this->assertArrayNotHasKey( 'note', $got[2] );
		$this->assertSame( array(), $this->listed( self::JORDAN ), 'it has left its sender\'s list' );
		$this->assertTrue( ZPREP_Dashboard::can_work_remake( self::SAM, $mine['remake_id'] ) );
		$this->assertInstanceOf( 'WP_Error', ZPREP_Assignments::create( self::SAM, self::JORDAN, $mine['job_key'] ), 'and nothing else: assigning is still a manager\'s' );

		// Taken by two people at once: the second is told, and the order stays the first one's.
		$again = $this->ask( $take, self::ALEX, array( 'remake_id' => $mine['remake_id'], 'assignee_id' => self::JORDAN ) );
		$this->assertSame( array( false, 409, 'Someone has already taken this order. It is in their list now.' ), array( $again[0], $again[1], $again[2]['message'] ) );
		$this->assertSame( self::SAM, ZPREP_Assignments::assignee_of( $mine['job_key'] ) );

		// Given to somebody. Whoever cannot be given work is refused BEFORE the order is taken.
		$gift = $this->sent( self::JORDAN );
		foreach ( array( self::DEVICE, 999 ) as $nobody ) {
			$no = $this->ask( $take, self::ALEX, array( 'remake_id' => $gift['remake_id'], 'assignee_id' => $nobody ) );
			$this->assertFalse( $no[0] );
			$this->assertSame( 'asked', $this->status( $gift ), 'it still waits' );
		}
		$this->assertTrue( $this->ask( $take, self::SAM, array( 'remake_id' => $gift['remake_id'], 'assignee_id' => self::RILEY ) )[0] );
		$this->assertSame( array( $gift['job_key'] ), $this->listed( self::RILEY ), 'someone without Prep is let in for the job they were given' );

		$this->assertSame( array( false, 404 ), array_slice( $this->ask( $take, self::ALEX, array( 'remake_id' => 999 ) ), 0, 2 ) );
		$this->assertSame( array( false, 403 ), array_slice( $this->ask( $take, self::ALEX, array( 'remake_id' => $gift['remake_id'] ), 'stale' ), 0, 2 ) );
	}

	public function test_taking_back_is_the_senders_while_it_waits(): void {
		$this->lets( array( self::JORDAN, self::SAM ), self::ALEX );
		$back = array( 'ZPREP_Shop_Desk', 'ajax_take_back' );
		$card = $this->sent( self::JORDAN );
		$post = array( 'remake_id' => $card['remake_id'] );
		foreach ( array( self::SAM, self::ALEX ) as $uid ) {
			$r = $this->ask( $back, $uid, $post );
			$this->assertSame( array( false, 'That order was not found.' ), array( $r[0], $r[2]['message'] ), 'not anybody else, a manager neither: they remove it' );
		}
		$this->assertSame( 'asked', $this->status( $card ) );
		$this->assertTrue( $this->ask( $back, self::JORDAN, $post )[0] );
		$this->assertSame( 'void', $this->status( $card ) );
		$this->assertSame( array(), $this->bell() );
		$this->assertSame( array(), $this->listed( self::ALEX ) );

		// A removed order never comes back, by being taken or by being taken back.
		$this->assertFalse( $this->ask( array( 'ZPREP_Shop_Desk', 'ajax_accept' ), self::ALEX, $post )[0] );
		$this->assertFalse( $this->ask( $back, self::JORDAN, $post )[0] );
		$this->assertSame( 'void', $this->status( $card ) );

		// Once it is taken it is too late, and that is said.
		$late = $this->sent( self::JORDAN );
		$this->ask( array( 'ZPREP_Shop_Desk', 'ajax_accept' ), self::ALEX, array( 'remake_id' => $late['remake_id'] ) );
		$r = $this->ask( $back, self::JORDAN, array( 'remake_id' => $late['remake_id'] ) );
		$this->assertStringContainsString( 'already been taken', $r[2]['message'] );
		$this->assertSame( 'open', $this->status( $late ) );

		// A manager removes a waiting one without taking it; its notice goes too.
		$gone = $this->sent( self::SAM );
		$this->assertSame( array( false, 403 ), array_slice( $this->ask( 'ajax_remake_set_status', self::SAM, array( 'remake_id' => $gone['remake_id'], 'status' => 'void' ) ), 0, 2 ) );
		$this->assertCount( 1, $this->bell() );
		$this->assertTrue( $this->ask( 'ajax_remake_set_status', self::ALEX, array( 'remake_id' => $gone['remake_id'], 'status' => 'void' ) )[0] );
		$this->assertSame( array(), $this->bell() );
	}

	public function test_who_may_send_one_at_all(): void {
		$send = array( 'ZPREP_Shop_Desk', 'ajax_shop_create' );
		$this->lets( array( self::JORDAN ), 0 );
		foreach ( array( self::ALEX, self::SAM, self::RILEY, self::DEVICE, 0 ) as $uid ) {
			$this->assertSame( array( false, 403 ), array_slice( $this->ask( $send, $uid, self::form() ), 0, 2 ), "user {$uid}" );
		}
		// The data side asks again: naming an order "sent" opens nothing by itself, nor does it for a remake.
		foreach ( array( self::SAM, self::RILEY, self::DEVICE, 0 ) as $uid ) {
			$this->assertSame( 'zprep_remake_forbidden', ZPREP_Remakes::create( self::order( array( 'from_shop' => true ) ), $uid )->get_error_code() );
		}
		$this->assertSame( 'zprep_remake_forbidden', ZPREP_Remakes::create( self::order(), self::JORDAN )->get_error_code(), 'and Jordan opens none at once' );
		$this->assertSame( 'zprep_remake_forbidden', ZPREP_Remakes::create( array( 'from_shop' => true, 'kind' => 'remake', 'customer_label' => 'Example Co', 'pieces' => array( array( 'qty' => 1, 'width' => 10, 'height' => 12 ) ) ), self::JORDAN )->get_error_code() );
		$this->assertSame( 0, (int) $this->db->get_var( 'SELECT COUNT(*) FROM wp_zprep_remakes' ) );

		// A manager's own order is open as they save it, whichever form it came from.
		$this->assertSame( 'open', ZPREP_Remakes::create( self::order( array( 'from_shop' => true ) ), self::ALEX )['status'] );
		// The purpose kept for tests is nobody's to pick.
		$this->assertSame( 'zprep_internal_no_purpose', ZPREP_Remakes::create( self::order( array( 'purpose_code' => ZPREP_Settings::TEST_PURPOSE ) ), self::ALEX )->get_error_code() );

		// The people list is for whoever takes orders too.
		$this->lets( array( self::JORDAN ), self::SAM );
		$this->assertTrue( $this->ask( 'ajax_users_list', self::SAM )[0] );
		$this->assertSame( array( false, 403 ), array_slice( $this->ask( 'ajax_users_list', self::JORDAN ), 0, 2 ) );
	}

	public function test_a_row_cut_before_it_was_entered_is_counted_and_not_cut_again(): void {
		$cut = array( 'cut_before' => '1' );
		$row = $this->saved( array( 'pieces' => array( self::piece( 6, 20, 15 ), self::piece( 2, 10, 8 ) + $cut ) ) );
		$this->assertSame( array( 'open', 1, 6 ), array( $row['status'], count( ZPREP_Remakes::measurements( $row, 'grey' ) ), ZPREP_Remakes::measurements( $row, 'grey' )[0]['qty'] ), 'only the rest is planned' );
		$fig = ZPREP_Remakes::figures( $row );
		$this->assertSame( array( 8, 2, 1960.0 ), array( $fig['pieces'], $fig['pieces_cut_before'], $fig['sq_in'] ) );
		$this->assertFalse( ZPREP_Remakes::nothing_left( $row ) );

		// Every row ticked: a manager's order is saved as cut, and one the shop sent is cut the moment it is taken.
		$all = $this->saved( array( 'pieces' => array( self::piece( 6, 20, 15 ) + $cut ) ) );
		$this->assertSame( 'cut', $all['status'] );
		$this->lets( array( self::JORDAN ), 0 );
		$sent = $this->sent( self::JORDAN, array( 'pieces' => array( self::piece( 6, 20, 15 ) + $cut ) ) );
		$this->assertSame( 'asked', $this->status( $sent ) );
		$got = $this->ask( array( 'ZPREP_Shop_Desk', 'ajax_accept' ), self::ALEX, array( 'remake_id' => $sent['remake_id'] ) );
		$this->assertSame( array( true, 'cut', 0 ), array( $got[0], $got[2]['remake']['status'], $got[2]['remake']['assignee_id'] ), 'not an empty card in somebody\'s list' );
		$this->assertTrue( ZPREP_Internal_Report::line( ZPREP_Remakes::get( $sent['remake_id'] ) )['cut'] );

		// "Not cut yet" opens it, and "Mark as cut" records it again though there is nothing on its plan.
		$back = ZPREP_Dashboard::mark_remake_cut( ZPREP_Remakes::get( $sent['remake_id'] ), self::ALEX, true );
		$this->assertSame( 'open', $back['remake']['status'] );
		$done = ZPREP_Dashboard::mark_remake_cut( ZPREP_Remakes::get( $sent['remake_id'] ), self::ALEX );
		$this->assertSame( array( true, 'cut' ), array( $done['complete'], $done['remake']['status'] ) );

		// Anything but a plain yes is not a tick, and an unticked row holds nothing about it.
		foreach ( array( '', '0', 'no', 'false', null, array() ) as $not ) {
			$rows = ZPREP_Remakes::normalize_internal_pieces( array( self::piece( 1, 10, 10 ) + array( 'cut_before' => $not ) ), array( 'grey' ) );
			$this->assertArrayNotHasKey( 'cut_before', $rows[0], json_encode( $not ) );
		}
	}

	public function test_an_order_read_from_a_photo_is_refused_until_its_rows_were_compared(): void {
		$photo = array( 'source' => 'photo' );
		$make  = function ( array $over ): array { return $this->ask( 'ajax_remake_create', self::ALEX, self::form( $over ) ); };
		$no    = $make( $photo );
		$this->assertSame( array( false, 'Compare each row with the photo, then tick that you have. Nothing is saved before that.' ), array( $no[0], $no[2]['message'] ) );
		foreach ( array( '', '0', 'yes' ) as $not ) {
			$this->assertFalse( $make( $photo + array( 'photo_checked' => $not ) )[0], "photo_checked = '{$not}'" );
		}
		// The word alone is not enough either: the numbers are checked here again.
		foreach ( array( array( self::piece( 1, 20, 40 ) ), array( array( 'kind' => 'custom', 'qty' => 2, 'width' => 'about 12', 'height' => 24 ) ), array( self::piece( 0, 10, 10 ) ) ) as $rows ) {
			$this->assertFalse( $make( $photo + array( 'photo_checked' => '1', 'pieces' => $rows ) )[0] );
		}
		$this->assertSame( 0, (int) $this->db->get_var( 'SELECT COUNT(*) FROM wp_zprep_remakes' ), 'nothing was saved' );

		$yes = $make( $photo + array( 'photo_checked' => '1' ) );
		$this->assertSame( array( true, 'photo', 'open' ), array( $yes[0], $yes[2]['remake']['source'], $yes[2]['remake']['status'] ) );
		$this->assertSame( '', $make( array() )[2]['remake']['source'], 'an order typed on the form needs no such word' );

		$this->lets( array( self::JORDAN ), 0 );
		$send = array( 'ZPREP_Shop_Desk', 'ajax_shop_create' );
		$this->assertFalse( $this->ask( $send, self::JORDAN, self::form( $photo ) )[0], 'the shop\'s own form is held to it as well' );
		$this->assertTrue( $this->ask( $send, self::JORDAN, self::form( $photo + array( 'photo_checked' => '1' ) ) )[0] );
	}

	public function test_the_year_end_page_counts_only_the_shops_own_use(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Settings::INTERNAL_OPT ] = ZPREP_Admin::sanitize_internal_orders( array( 'purposes_text' => "fixtures,FIX,Shop fixtures\nahead,AHD,Ahead of its estimate, by hand [customer] [measured]\nredo,RED,Done again [not counted]" ) );
		$this->assertSame(
			array(
				'fixtures' => array( 'label' => 'Shop fixtures', 'code' => 'FIX' ),
				'ahead'    => array( 'label' => 'Ahead of its estimate, by hand', 'code' => 'AHD', 'sizes' => 'measured', 'customer' => true, 'counted' => false ),
				'redo'     => array( 'label' => 'Done again', 'code' => 'RED', 'counted' => false ),
			),
			ZPREP_Settings::internal_purposes(),
			'what a label ends with is read, in any order, and taken off it'
		);
		$this->assertSame( array( true, false, false, false ), array_map( array( 'ZPREP_Remakes', 'purpose_counted' ), array( 'fixtures', 'ahead', 'redo', ZPREP_Settings::TEST_PURPOSE ) ) );
		$this->assertTrue( ZPREP_Remakes::purpose_counted( 'a purpose no longer offered' ) );

		$one = array( 'pieces' => array( self::piece( 1, 10, 10 ) ) );
		$this->saved( $one + array( 'purpose_code' => 'fixtures' ) );
		$this->saved( $one + array( 'purpose_code' => 'ahead' ) );
		$this->saved( $one + array( 'purpose_code' => 'redo', 'source' => 'photo', 'photo_checked' => true ) );
		$this->lets( array( self::JORDAN ), 0 );
		$this->sent( self::JORDAN, $one + array( 'purpose_code' => 'fixtures' ) );
		$this->db->insert( 'wp_zprep_remakes', array( 'created_at' => gmdate( 'Y' ) . '-02-01 08:00:00', 'created_by' => self::ACCOUNT, 'kind' => 'internal', 'purpose_code' => ZPREP_Settings::TEST_PURPOSE, 'customer_label' => 'Test Customer: panels', 'measurements' => '[{"kind":"custom","qty":99,"width":10,"height":10}]', 'status' => 'open' ) );

		$lines = ZPREP_Internal_Report::rows( (int) gmdate( 'Y' ) );
		$this->assertCount( 4, $lines, 'a test order is not on the page at all' );
		$tot = ZPREP_Internal_Report::totals( $lines );
		$this->assertSame( array( 1, 1 ), array( $tot['all']['orders'], $tot['all']['pieces'] ), 'the one order that is the shop\'s own use and taken' );
		$this->assertSame( array( 'fixtures' ), array_keys( $tot['by_purpose'] ) );
		$this->assertSame( array( 2, 2, 1 ), array( $tot['not_counted']['orders'], $tot['not_counted']['pieces'], $tot['waiting'] ), 'the rest is added up apart, and what waits is said' );
		$this->assertSame(
			array( 'Counted as own use', 'yes', 'no (a customer\'s job, paperwork to follow)', 'no', 'no (waiting to be taken)' ),
			array_map( static function ( $r ) { return $r[ count( $r ) - 1 ]; }, ZPREP_Internal_Report::csv_rows( $lines ) )
		);

		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		ob_start();
		ZPREP_Internal_Report::render_page();
		$html = (string) ob_get_clean();
		foreach ( array( 'Not the shop&#039;s own use (not counted above)', '1 order sent by the shop is still waiting', 'waiting to be taken; not counted', 'from a photo' ) as $said ) {
			$this->assertStringContainsString( $said, $html );
		}
		$this->assertStringNotContainsString( 'panels', $html );

		// A year that holds nothing but tests is not a year of the page.
		$this->db->insert( 'wp_zprep_remakes', array( 'created_at' => '2031-02-01 08:00:00', 'kind' => 'internal', 'purpose_code' => ZPREP_Settings::TEST_PURPOSE, 'measurements' => '[]', 'status' => 'open' ) );
		$this->assertSame( array( (int) gmdate( 'Y' ) ), ZPREP_Remakes::internal_years() );
		// And without any of this the totals say so by saying nothing.
		$this->assertSame( array( null, 0 ), array( ZPREP_Internal_Report::totals( array( $lines[0] ) )['not_counted'], ZPREP_Internal_Report::totals( array( $lines[0] ) )['waiting'] ) );
	}

	public function test_a_purpose_says_yes_or_no_plainly(): void {
		$one = static function ( array $more ): array { return ZPREP_Settings::clean_internal_purposes( array( $more + array( 'key' => 'k', 'code' => 'KAY', 'label' => 'Kay' ) ) )['k']; };
		$this->assertSame( array( 'label' => 'Kay', 'code' => 'KAY' ), $one( array() ), 'a business that sets nothing more keeps exactly what it had' );
		$this->assertSame( array( 'label' => 'Kay', 'code' => 'KAY' ), $one( array( 'counted' => 'yes', 'customer' => 'no' ) ) );
		foreach ( array( false, 0, '0', 'No', 'off' ) as $no ) {
			$this->assertFalse( $one( array( 'counted' => $no ) )['counted'] );
		}
		foreach ( array( true, 1, 'Yes', 'on' ) as $yes ) {
			$this->assertSame( array( true, false ), array( $one( array( 'customer' => $yes ) )['customer'], $one( array( 'customer' => $yes ) )['counted'] ) );
		}
		$this->assertArrayNotHasKey( 'customer', $one( array( 'customer' => 'maybe' ) ) );
		$this->assertSame( array(), ZPREP_Settings::clean_internal_purposes( array( array( 'key' => ZPREP_Settings::TEST_PURPOSE, 'code' => 'TST', 'label' => 'Tests' ) ) ), 'the key kept for test orders is nobody\'s' );
		// The settings page writes back what it read.
		$stored = ZPREP_Admin::sanitize_internal_orders( array( 'purposes_text' => "a,AAA,One [not counted]\nb,BBB,Two [customer]" ) );
		$this->assertSame( $stored, ZPREP_Admin::sanitize_internal_orders( $stored ) );
	}

	public function test_a_cost_rate_that_came_later_is_kept_when_the_order_is_taken(): void {
		$this->lets( array( self::JORDAN ), 0 );
		$a = $this->sent( self::JORDAN );
		$GLOBALS['zdz_test_options'][ ZPREP_Settings::COST_RATES_OPT ] = array( '*' => 0.02 );
		$b = $this->sent( self::JORDAN );
		$GLOBALS['zdz_test_options'][ ZPREP_Settings::COST_RATES_OPT ] = array( '*' => 0.5 );
		foreach ( array( $a, $b ) as $c ) {
			$this->assertTrue( $this->ask( array( 'ZPREP_Shop_Desk', 'ajax_accept' ), self::ALEX, array( 'remake_id' => $c['remake_id'] ) )[0] );
		}
		$this->assertSame( array( 0.5, 0.02 ), array( (float) ZPREP_Remakes::get( $a['remake_id'] )['cost_rate'], (float) ZPREP_Remakes::get( $b['remake_id'] )['cost_rate'] ), 'one that had none gets today\'s; one on file does not move' );
	}
}
