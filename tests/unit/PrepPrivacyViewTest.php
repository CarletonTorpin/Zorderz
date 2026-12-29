<?php
/**
 * Prep for an account in Privacy View, and its test orders. Whole requests: through the app's own lock, the handler and the
 * coding of the reply, as the site runs them.
 *
 *   - closed until an administrator opens it: nothing is declared to the platform and every request is refused;
 *   - opened, exactly seven requests are its own; every other one of this app's, a page of its settings and the year-end
 *     spreadsheet are refused by the app itself;
 *   - what it is sent holds no customer, no number, no person: a card is built from a list of fields; when the coder cannot
 *     run, the words are not sent; when a reply cannot be read, nothing is;
 *   - whatever it posts, an order it makes is a test: the purpose, the name, waiting; it opens nobody's job but its own;
 *   - a test order never reaches the shop: only its maker and one administrator have it in a list, may open it, take it or
 *     be given it; the bell rings for that administrator alone; it is on no count, ledger or usage record.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-shop-doubles.php';

final class PrepPrivacyViewTest extends ZPrepSh_Case {

	protected function setUp(): void {
		parent::setUp();
		$this->open_prep();
	}

	/**
	 * One whole request of the account's: the lock, the handler WordPress would run, and what leaves the site.
	 *
	 * @return array{0:?bool,1:int,2:mixed,3:string} ok, status, the data that was sent, and the text of it.
	 */
	private function request( string $action, array $post = array(), int $uid = self::ACCOUNT ): array {
		if ( ! zprepio_doubles_are_live( 'wp_send_json_error', 'wp_send_json_success', 'check_ajax_referer', 'wp_die' ) ) {
			$this->markTestSkipped( 'another test file defined the JSON reply functions first' );
		}
		$handlers = array(
			'zprep_internal_shop_create' => array( 'ZPREP_Shop_Desk', 'ajax_shop_create' ),
			'zprep_internal_accept'      => array( 'ZPREP_Shop_Desk', 'ajax_accept' ),
			'zprep_internal_take_back'   => array( 'ZPREP_Shop_Desk', 'ajax_take_back' ),
		);
		$handler  = $handlers[ $action ] ?? array( 'ZPREP_Dashboard', 'ajax_' . substr( $action, 6 ) );
		$GLOBALS['zdz_test_current_user'] = $uid;
		$GLOBALS['zdz_test_filters']['wp_doing_ajax'] = static function () { return true; };
		$_POST                            = array( 'action' => $action, 'nonce' => 'good' ) + $post;
		$_REQUEST                         = $_POST;
		$level                            = ob_get_level();
		$got                              = array( null, 0, 'nothing', '' );
		ob_start();
		$own = ob_get_level();
		try {
			ZPREP_Privacy_View::guard();
			call_user_func( $handler );
		} catch ( ZPrepIo_Stop $stop ) {
			$got = array( $stop->ok, $stop->status, $stop->data, '' );
			if ( ob_get_level() > $own ) { // the reply is written as WordPress writes it, and leaves through the buffers
				echo json_encode( array( 'success' => $stop->ok, 'data' => $stop->data ) );
				while ( ob_get_level() > $own ) {
					ob_end_flush();
				}
				$text = (string) ob_get_contents();
				$said = json_decode( $text, true );
				$got  = array( $said['success'] ?? null, $stop->status, $said['data'] ?? null, $text );
			}
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			$_POST = $_REQUEST = array();
			$GLOBALS['zdz_test_current_user'] = 0;
			unset( $GLOBALS['zdz_test_filters']['wp_doing_ajax'] );
		}
		return $got;
	}

	private function make( array $over = array() ): array {
		$r = $this->request( 'zprep_internal_shop_create', self::form( $over ) );
		$this->assertTrue( $r[0], (string) json_encode( $r[2] ) );
		return $r[2]['remake'];
	}

	public function test_closed_until_an_administrator_opens_it(): void {
		unset( $GLOBALS['zdz_test_options'][ ZPREP_Privacy_View::MODE_OPTION ] );
		$this->assertSame( array( 'x' ), ZPREP_Privacy_View::allowed_apps( array( 'x' ) ) );
		$this->assertSame( array( 'x' ), ZPREP_Privacy_View::allowed_ajax( array( 'x' ) ) );
		foreach ( array( 'ajax_keys', 'net_actions', 'net_value_keys', 'app_phrases' ) as $list ) {
			$this->assertSame( array(), ZPREP_Privacy_View::$list( array() ), $list );
		}
		foreach ( array_keys( ZPREP_Privacy_View::ACTIONS ) as $a ) {
			$this->assertSame( array( false, 403 ), array_slice( $this->request( $a ), 0, 2 ), $a );
		}
		$this->assertFalse( ZPREP_Photo_Order::can_make( self::ACCOUNT ) );
		$this->assertSame( 'zprep_remake_forbidden', ZPREP_Remakes::create( self::order( array( 'from_shop' => true ) ), self::ACCOUNT )->get_error_code(), 'and the data side says no by itself' );
		foreach ( array( 'yes', '1', 'look', null, array( 'on' ) ) as $odd ) {
			$GLOBALS['zdz_test_options'][ ZPREP_Privacy_View::MODE_OPTION ] = $odd;
			$this->assertFalse( ZPREP_Privacy_View::open(), 'anything but "on" is off' );
		}
	}

	public function test_what_is_declared_to_the_platform(): void {
		$this->assertSame( array( 'x', 'prep' ), ZPREP_Privacy_View::allowed_apps( array( 'x' ) ) );
		$this->assertSame( array_keys( ZPREP_Privacy_View::ACTIONS ), ZPREP_Privacy_View::allowed_ajax( array() ) );
		$this->assertSame( ZPREP_Privacy_View::ACTIONS, ZPREP_Privacy_View::ajax_keys( array() ) );
		foreach ( ZPREP_Privacy_View::net_actions( array() ) as $a => $how ) {
			$this->assertArrayHasKey( $a, ZPREP_Privacy_View::ACTIONS );
			$this->assertSame( array( 'own' => true ), $how );
		}
		foreach ( ZPREP_Privacy_View::app_phrases( array() ) as $p ) {
			$this->assertMatchesRegularExpression( '/\A[A-Za-z][A-Za-z ,.\'&\/()\-]* [A-Za-z ,.\'&\/()\-]*\z/', $p, 'whole phrases of two words or more' );
		}
		// Every request named here has a handler, and every field the form sends is on its row.
		$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-dashboard.php' ) . file_get_contents( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/class-zprep-shop-desk.php' );
		foreach ( array_keys( ZPREP_Privacy_View::ACTIONS ) as $a ) {
			$this->assertStringContainsString( "'wp_ajax_{$a}'", $src );
		}
	}

	public function test_every_other_request_of_this_app_ends_at_the_lock(): void {
		$src = '';
		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/zorderz-apps/apps/prep/includes/*.php' ) as $f ) {
			$src .= (string) file_get_contents( $f );
		}
		preg_match_all( "/'wp_ajax_(zprep_[a-z_]+)'/", $src, $m );
		$all = array_values( array_unique( $m[1] ) );
		$this->assertGreaterThan( 25, count( $all ), '(the list was read)' );
		foreach ( array_diff( $all, array_keys( ZPREP_Privacy_View::ACTIONS ) ) as $a ) {
			$r = $this->locked( $a );
			$this->assertSame( array( false, 403, 'zdz_privacy_view' ), array( $r[0], $r[1], $r[2]['code'] ?? '' ), $a );
		}
		foreach ( array( 'ZPREP_Lookup', 'zprep_lookup ', 'zprep-lookup', 'zprepanything' ) as $odd ) {
			$this->assertSame( array( false, 403 ), array_slice( $this->locked( $odd ), 0, 2 ), $odd );
		}
		$this->assertNull( $this->locked( 'zdz_something_else' ), 'another app\'s request is not this app\'s to judge' );
		$this->assertNull( $this->locked( 'zprep_lookup', array(), self::JORDAN ), 'nor is anybody else\'s' );

		// Prep's pages in wp-admin, and the year-end spreadsheet.
		foreach ( array( array( 'page' => 'zprep-settings' ), array( 'page' => 'zprep-internal-orders' ), array( 'action' => ZPREP_Internal_Report::CSV_ACTION ), array( 'action' => ZPREP_Shop_Admin::ACTION ) ) as $q ) {
			$r = $this->locked( $q['action'] ?? '', array_diff_key( $q, array( 'action' => 1 ) ), self::ACCOUNT, false );
			$this->assertNotNull( $r, json_encode( $q ) );
			$this->assertNull( $r[0], 'wp_die, not a reply' );
		}
		$this->assertNull( $this->locked( '', array( 'page' => 'zprep-settings' ), self::ALEX, false ) );
	}

	/** The lock alone: what it answered, or null when it let the request by. */
	private function locked( string $action, array $get = array(), int $uid = self::ACCOUNT, bool $ajax = true ): ?array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		$GLOBALS['zdz_test_filters']['wp_doing_ajax'] = static function () use ( $ajax ) { return $ajax; };
		$_GET                             = $get;
		$_REQUEST                         = $get + array( 'action' => $action );
		$level                            = ob_get_level();
		try {
			ZPREP_Privacy_View::guard();
			return null;
		} catch ( ZPrepIo_Stop $stop ) {
			return array( $stop->ok, $stop->status, $stop->data );
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			$_GET = $_REQUEST = array();
			$GLOBALS['zdz_test_current_user'] = 0;
			unset( $GLOBALS['zdz_test_filters']['wp_doing_ajax'] );
		}
	}

	public function test_an_order_it_makes_is_always_a_test(): void {
		$card = $this->make( array( 'customer_label' => 'Jig covers', 'purpose_code' => 'general', 'from_shop' => '', 'pieces' => array( self::piece( 6, 20, 15, '12.50' ) ) ) );
		$row  = ZPREP_Remakes::get( $card['remake_id'] );
		$this->assertSame(
			array( ZPREP_Settings::TEST_PURPOSE, 'Test Customer: Jig covers', 'asked', (string) self::ACCOUNT, 'TEST-' . gmdate( 'y' ) . '-001', '' ),
			array( $row['purpose_code'], $row['customer_label'], $row['status'], (string) $row['created_by'], $row['ref_code'], json_decode( $row['measurements'], true )[0]['sell_each'] ),
			'whatever was posted'
		);
		$this->assertSame( array( 'Test Customer: Jig covers', 'the bench crew', true, 'You', 'your administrator', 'Test (Privacy View)', false ), array( $card['title'], $card['for_whom'], $card['mine'], $card['sent_by_name'], $card['sent_to_name'], $card['purpose_label'], $card['counted'] ), 'its own words come back as it wrote them' );
		$this->assertSame( array( array( self::ALEX, $card['remake_id'] ) ), array_map( static function ( $n ) { return array_slice( $n, 0, 2 ); }, $this->bell() ), 'and the bell rings for one administrator' );

		// A shop's own numbers never skip for a test, and tests are numbered among themselves.
		$this->assertSame( 'INT-GEN-' . gmdate( 'y' ) . '-001', $this->saved()['ref_code'] );
		$this->assertSame( 'TEST-' . gmdate( 'y' ) . '-002', $this->make()['ref_code'] );
		$this->assertSame( 'INT-GEN-' . gmdate( 'y' ) . '-002', $this->saved()['ref_code'] );

		// The data side by itself: not a remake, not one opened at once, and with no administrator chosen no bell at all.
		foreach ( array( self::order(), array( 'kind' => 'remake', 'from_shop' => true, 'customer_label' => 'Example Co', 'pieces' => array( array( 'qty' => 1, 'width' => 10, 'height' => 12 ) ) ) ) as $args ) {
			$this->assertSame( 'In Privacy View, only a test order can be sent.', ZPREP_Remakes::create( $args, self::ACCOUNT )->get_error_message() );
		}
		$GLOBALS['zdz_test_options']['zdz_privacy_view_dm_to'] = 0;
		$before = count( $this->bell() );
		$this->make();
		$this->assertCount( $before, $this->bell() );
	}

	public function test_the_name_begins_with_the_businesss_test_mark(): void {
		$this->assertSame( 'Test Customer: panels', ZPREP_Privacy_View::test_name( 'panels' ) );
		foreach ( array( 'Test Customer panels', 'test customer: panels', ' TEST CUSTOMER -  Test Customer: panels' ) as $already ) {
			$this->assertSame( 'Test Customer: panels', ZPREP_Privacy_View::test_name( $already ), 'and only once' );
		}
		$this->assertSame( 'Test Customer: Test Customers panels', ZPREP_Privacy_View::test_name( 'Test Customers panels' ), 'whole words' );
		$this->assertSame( 'Test Customer: test order', ZPREP_Privacy_View::test_name( '   ' ) );
		$GLOBALS['zdz_test_options']['zdz_test_mark'] = 'Sample Person';
		$this->assertSame( 'Sample Person: panels', ZPREP_Privacy_View::test_name( 'panels' ), 'the business\'s own mark' );
	}

	public function test_a_day_holds_only_so_many(): void {
		for ( $i = 0; $i < ZPREP_Privacy_View::MAX_PER_DAY; $i++ ) {
			$this->assertTrue( ZPREP_Privacy_View::count_today( self::ACCOUNT ) );
		}
		$r = $this->request( 'zprep_internal_shop_create', self::form() );
		$this->assertSame( array( false, 'That is as many test orders as can be made in a day. Try again tomorrow.' ), array( $r[0], $r[2]['message'] ) );
		$this->assertSame( array(), $this->bell() );
	}

	public function test_a_test_order_never_reaches_the_shop(): void {
		$this->lets( array( self::JORDAN ), self::SAM );
		$card  = $this->make();
		$id    = $card['remake_id'];
		$key   = $card['job_key'];
		$two   = array( self::ALEX, self::ACCOUNT );
		$every = array( self::ALEX, self::JORDAN, self::SAM, self::RILEY, self::DEVICE, self::CASEY, self::ACCOUNT, self::ROBIN );
		$see   = function () use ( $every, $key ): array {
			return array_values( array_filter( $every, function ( $uid ) use ( $key ) { return in_array( $key, $this->listed( $uid ), true ); } ) );
		};
		$work  = static function () use ( $every, $id ): array {
			return array_values( array_filter( $every, static function ( $uid ) use ( $id ) { return ZPREP_Dashboard::can_work_remake( $uid, $id ); } ) );
		};
		$this->assertSame( array( $two, $two ), array( $see(), $work() ), 'while it waits: not another administrator, not the person shop orders go to' );
		$take = array( 'ZPREP_Shop_Desk', 'ajax_accept' );
		foreach ( array( self::ROBIN, self::CASEY, self::SAM ) as $uid ) {
			$this->assertSame( array( false, 404 ), array_slice( $this->ask( $take, $uid, array( 'remake_id' => $id ) ), 0, 2 ), 'nor can they take it' );
			$this->assertSame( array( false, 403 ), array_slice( $this->ask( 'ajax_compute_cuts', $uid, array( 'measurements' => '[]', 'source_job' => $key ) ), 0, 2 ), 'or open its plan by its key' );
		}
		$this->assertFalse( $this->ask( 'ajax_remake_set_status', self::ROBIN, array( 'remake_id' => $id, 'status' => 'void' ) )[0], 'or remove it' );
		$this->assertFalse( $this->ask( $take, self::ALEX, array( 'remake_id' => $id, 'assignee_id' => self::JORDAN ) )[0], 'its administrator cannot give it to the shop' );
		$this->assertSame( 'asked', $this->status( $card ) );

		$this->assertTrue( $this->ask( $take, self::ALEX, array( 'remake_id' => $id ) )[0] );
		$this->assertSame( array( 'open', $two, $two ), array( $this->status( $card ), $see(), $work() ), 'and once it is taken' );
		$this->assertSame( self::ALEX, ZPREP_Assignments::assignee_of( $key ) );
		$this->assertSame( 'zprep_assign_test', ZPREP_Assignments::create( self::ALEX, self::JORDAN, $key )->get_error_code(), 'an ordinary assignment is held to the same' );
		$this->assertSame( 'zprep_assign_test', ZPREP_Assignments::create( self::ROBIN, self::ALEX, $key )->get_error_code() );
		$this->assertFalse( $this->ask( 'ajax_unassign', self::ROBIN, array( 'job_key' => $key ) )[0] );
		$this->assertIsArray( ZPREP_Assignments::create( self::ALEX, self::ACCOUNT, $key ) );

		$list = array_column( $this->ask( 'ajax_remakes_list', self::ROBIN )[2]['remakes'], 'job_key' );
		$this->assertNotContains( $key, $list, 'the manager\'s window leaves it out' );
		$this->assertContains( $key, array_column( $this->ask( 'ajax_remakes_list', self::ALEX )[2]['remakes'], 'job_key' ) );
		$this->assertSame( 0, ZPREP_Queue_Counts::counts_from( array( 'configured' => true, 'jobs' => ZPREP_Dashboard::shop_jobs_for( self::ALEX )['top'] ), time() )['to_cut'], 'no home tile counts it' );

		// Cut: on no usage record; and nothing went to the shop's leftovers or the year-end page on the way.
		$this->assertTrue( $this->ask( 'ajax_compute_cuts', self::ALEX, array( 'measurements' => '[]', 'source_job' => $key, 'use_leftovers' => '1' ) )[0] );
		$this->assertTrue( $this->ask( 'ajax_remake_mark_cut', self::ALEX, array( 'remake_id' => $id ) )[0] );
		$this->assertSame( array( 'cut', array() ), array( $this->status( $card ), $GLOBALS['zdz_test_prep_usage'] ) );
		$this->assertSame( array(), array_filter( $this->db->log, static function ( $sql ) { return false !== strpos( $sql, ZPREP_Leftovers::table_name() ); } ) );
		$this->assertSame( array(), ZPREP_Internal_Report::rows( (int) gmdate( 'Y' ) ) );
	}

	/** It is offered as somebody to give work to only to its administrator, for its tests; ordinary work it is never given. */
	public function test_ordinary_work_is_never_given_to_it(): void {
		$this->open_prep();
		$who = function ( int $uid ): array { return array_column( $this->ask( 'ajax_users_list', $uid )[2]['users'], 'role_label', 'id' ); };
		$this->assertArrayNotHasKey( self::ACCOUNT, $who( self::ROBIN ) );
		$this->assertArrayNotHasKey( self::DEVICE, $who( self::ROBIN ) );
		$this->assertSame( 'Privacy View: test orders only', $who( self::ALEX )[ self::ACCOUNT ] );

		$no = ZPREP_Assignments::create( self::ALEX, self::ACCOUNT, 'est:1001', 'Example Co' );
		$this->assertTrue( is_wp_error( $no ) );
		$this->assertSame( 'That account is in Privacy View: it can be given test orders only.', $no->get_error_message() );
		$this->lets( array( self::JORDAN ), self::ALEX );
		$card = $this->sent( self::JORDAN );
		$said = $this->ask( array( 'ZPREP_Shop_Desk', 'ajax_accept' ), self::ALEX, array( 'remake_id' => $card['remake_id'], 'assignee_id' => self::ACCOUNT ) );
		$this->assertSame( array( false, 'asked' ), array( $said[0], $this->status( $card ) ), 'and the order still waits' );

		$test = $this->sent( self::ACCOUNT );
		$this->assertTrue( $this->ask( array( 'ZPREP_Shop_Desk', 'ajax_accept' ), self::ALEX, array( 'remake_id' => $test['remake_id'], 'assignee_id' => self::ACCOUNT ) )[0] );
		$this->assertSame( self::ACCOUNT, ZPREP_Assignments::assignee_of( $test['job_key'] ) );
	}

	public function test_a_roll_order_that_is_a_test_leaves_no_offcut_in_the_library(): void {
		$roll = array( 'stock' => 'roll', 'sheet_w' => '', 'sheet_l' => '', 'pieces' => array( self::piece( 1, 20, 50 ) ) );
		$card = $this->make( $roll );
		$logs = function (): bool { return (bool) array_filter( $this->db->log, static function ( $sql ) { return false !== strpos( $sql, ZPREP_Leftovers::table_name() ); } ); };
		$this->assertTrue( $this->request( 'zprep_compute_cuts', array( 'measurements' => '[]', 'source_job' => $card['job_key'], 'use_leftovers' => '1' ) )[0] );
		$this->assertFalse( $logs() );
		$real = $this->saved( $roll );
		$this->ask( 'ajax_compute_cuts', self::ALEX, array( 'measurements' => '[]', 'source_job' => ZPREP_Remakes::job_key( (int) $real['id'] ) ) );
		$this->assertTrue( $logs(), '(the same order of the shop\'s own does look there)' );
	}

	public function test_it_changes_and_opens_only_its_own(): void {
		$mine  = $this->make();
		$shops = $this->saved();
		$this->db->insert( 'wp_zprep_remakes', array( 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'created_by' => 70, 'kind' => 'internal', 'purpose_code' => ZPREP_Settings::TEST_PURPOSE, 'customer_label' => 'Test Customer: x', 'measurements' => '[]', 'status' => 'asked' ) );
		$other = (int) $this->db->insert_id;
		foreach ( array( (int) $shops['id'], $other, 999, 0 ) as $id ) {
			foreach ( array( 'zprep_remake_mark_cut' => array(), 'zprep_internal_take_back' => array(), 'zprep_remake_set_status' => array( 'status' => 'void' ), 'zprep_compute_cuts' => array( 'measurements' => '[]', 'source_job' => 'remake:' . $id ) ) as $a => $more ) {
				$r = $this->request( $a, array( 'remake_id' => (string) $id ) + $more );
				$this->assertSame( array( false, 403 ), array( $r[0], $r[1] ), "{$a} on {$id}" );
			}
		}
		$this->assertSame( 'open', ZPREP_Remakes::get( (int) $shops['id'] )['status'] );
		foreach ( array( 'est:1001', '1001', 'lead:7', '', 'remake:' . $mine['remake_id'] . ' or 1' ) as $job ) {
			$this->assertSame( array( false, 403 ), array_slice( $this->request( 'zprep_compute_cuts', array( 'measurements' => '[]', 'source_job' => $job, 'lead_id' => '7' ) ), 0, 2 ), "a customer's job does not open: '{$job}'" );
		}
		foreach ( array( 'open', 'done', 'cut', 'VOID', '' ) as $st ) {
			$this->assertSame( array( false, 403 ), array_slice( $this->request( 'zprep_remake_set_status', array( 'remake_id' => (string) $mine['remake_id'], 'status' => $st ) ), 0, 2 ), 'its status is only ever "removed"' );
		}

		// Its own: planned, taken back; another, taken by its administrator, marked cut and removed.
		$plan = $this->request( 'zprep_compute_cuts', array( 'measurements' => '[]', 'source_job' => $mine['job_key'] ) );
		$this->assertTrue( $plan[0] );
		$this->assertSame( array( 'w' => 24, 'l' => 32 ), array_map( 'intval', $plan[2]['stock_sheet'] ) );
		$this->assertTrue( $this->request( 'zprep_internal_take_back', array( 'remake_id' => (string) $mine['remake_id'] ) )[0] );
		$this->assertSame( array( 'void', array() ), array( $this->status( $mine ), $this->bell() ) );
		$two = $this->make();
		$this->assertSame( array( false, 409 ), array_slice( $this->request( 'zprep_remake_mark_cut', array( 'remake_id' => (string) $two['remake_id'] ) ), 0, 2 ), 'one that waits is not cut' );
		$this->ask( array( 'ZPREP_Shop_Desk', 'ajax_accept' ), self::ALEX, array( 'remake_id' => $two['remake_id'] ) );
		$cut = $this->request( 'zprep_remake_mark_cut', array( 'remake_id' => (string) $two['remake_id'] ) );
		$this->assertSame( array( true, 'cut', true, 'Your administrator' ), array( $cut[0], $cut[2]['remake']['status'], $cut[2]['complete'], $cut[2]['remake']['assignee_name'] ) );
		$this->assertStringNotContainsString( 'cut_by', $cut[3] );
		$this->assertTrue( $this->request( 'zprep_remake_set_status', array( 'remake_id' => (string) $two['remake_id'], 'status' => 'void' ) )[0] );
		$this->assertSame( 'void', $this->status( $two ) );
	}

	/** Words that must not be in anything the account is sent. */
	const PRIVATE_WORDS = array( 'Riley Example', 'riley example', 'Example', 'Jordan', 'Robin', 'Alex', '1001', '20417', '555-0142', 'Sampletown Road' );

	private function shop_with_customers(): void {
		$GLOBALS['zdz_test_options'][ ZPREP_Settings::INTERNAL_OPT ] = array( 'purposes' => array( array( 'key' => 'general', 'label' => 'Internal use', 'code' => 'GEN' ), array( 'key' => 'ahead', 'label' => 'Paperwork to follow', 'code' => 'AHD', 'customer' => true ) ) );
		$r = ZPREP_Remakes::create( array( 'customer_label' => 'Riley Example', 'parent_label' => 'Riley Example, est 1001', 'parent_job_key' => 'est:1001', 'reason_text' => 'riley example asked for grey', 'standard_note' => 'call Riley Example', 'install_date' => 'ask Jordan', 'pieces' => array( array( 'kind' => 'riley_example', 'qty' => 2, 'width' => 10, 'height' => 12, 'notes' => 'for RILEY  EXAMPLE' ) ) ), self::ALEX );
		ZPREP_Assignments::create( self::ALEX, self::JORDAN, ZPREP_Remakes::job_key( (int) $r['id'] ) );
		$this->saved( array( 'purpose_code' => 'ahead', 'customer_label' => 'riley example', 'for_whom' => 'riley example', 'reason_text' => 'riley example wants it Friday' ) );
	}

	public function test_what_it_is_sent_names_nobody(): void {
		$this->shop_with_customers();
		$list = $this->request( 'zprep_remakes_list' );
		$this->assertTrue( $list[0] );
		$this->assertCount( 2, $list[2]['remakes'] );
		$this->assertSame( array( 'remakes', 'can_manage', 'mode' ), array_keys( $list[2] ) );
		$this->assertFalse( $list[2]['can_manage'] );
		foreach ( self::PRIVATE_WORDS as $word ) {
			$this->assertStringNotContainsString( $word, $list[3], $word );
		}
		$one = array_column( $list[2]['remakes'], null, 'kind' );
		$this->assertMatchesRegularExpression( '/\A[A-Za-z]{4}·[0-9A-Z]{4}[0-9A-Z_]\z/u', $one['remake']['title'], 'a code' );
		$this->assertSame( $one['remake']['title'], $one['internal']['title'], 'the same customer is the same code' );
		$this->assertSame( array( '', 'custom', '', 0, false ), array( $one['remake']['parent_job_key'], $one['remake']['measurements'][0]['kind'], $one['remake']['install_date'], $one['remake']['assignee_id'], $one['remake']['mine'] ) );
		$this->assertSame( array( 2, 10, 12 ), array( $one['remake']['measurements'][0]['qty'], (int) $one['remake']['measurements'][0]['width_in'], (int) $one['remake']['measurements'][0]['height_in'] ), 'numbers of pieces are what it is there to see' );

		// The queue: a customer's job is its code and what the card draws; it does not open.
		$job = ZPREP_Privacy_View::code_job( array(
			'lead_id' => 20417, 'customer' => 'Riley Example', 'customer_id' => '20417', 'description' => 'Riley Example, 555-0142', 'estimate_number' => '1001', 'city' => '', 'date' => 'see Jordan', 'cut_count' => 6,
			'install_fallback' => array( 'line' => 'Fri, Sampletown Road' ), 'billing_note' => '', 'assignee_name' => 'Robin', 'plan_preview' => array( 'pieces' => 6, 'area' => array( 'grey' => 12.5, 'Riley Example' => 1 ) ), 'match' => array( 'diffs' => array( 'Riley Example' ) ), 'something_new' => 'Riley Example',
		) );
		foreach ( self::PRIVATE_WORDS as $word ) {
			$this->assertStringNotContainsString( $word, json_encode( $job ), $word );
		}
		$this->assertSame( array( 0, true, 6, array( 'pieces' => 6, 'area' => array( 'grey' => 12.5 ) ) ), array( $job['lead_id'], $job['pv_locked'], $job['cut_count'], $job['plan_preview'] ) );
		$this->assertArrayNotHasKey( 'test', $job );
	}

	/** A customer whose name is a word of an address: the address and the link go whole, never "r.k@" beside a code. */
	public function test_an_address_or_a_link_in_a_note_is_hidden_whole(): void {
		$card = ZPREP_Privacy_View::code_card( array( 'kind' => 'remake', 'title' => 'Acme', 'reason_text' => 'Acme wrote from r.k@acme.example, see https://acme.example/r-k', 'measurements' => array( array( 'notes' => 'ask R.K@ACME.example' ) ) ), self::ACCOUNT );
		$code = '[A-Za-z]{4}·[0-9A-Z]{4}[0-9A-Z_]';
		$this->assertMatchesRegularExpression( '/\A' . $code . ' wrote from ' . $code . ', see \[link\]\z/u', $card['reason_text'] );
		$this->assertMatchesRegularExpression( '/\Aask ' . $code . '\z/u', $card['measurements'][0]['notes'] );
		$this->assertStringNotContainsStringIgnoringCase( 'r.k', json_encode( $card ) );
	}

	public function test_a_reply_it_cannot_read_is_refused_and_a_buffer_is_never_lost(): void {
		$out = static function ( string $text, int $phase = PHP_OUTPUT_HANDLER_FINAL ): string { return ZPREP_Privacy_View::code_output( $text, $phase ); };
		$set = new ReflectionProperty( 'ZPREP_Privacy_View', 'pending' );
		$set->setAccessible( true );
		$this->assertSame( 'as it is', $out( 'as it is' ), 'for anybody else the reply is not touched' );
		foreach ( array( 'Warning: something <br>', '', '[]', '{"data":1}', '"x"' ) as $broken ) {
			$set->setValue( null, array( 'action' => 'zprep_remakes_list', 'uid' => self::ACCOUNT ) );
			$this->assertSame( array( 'success' => false, 'data' => array( 'message' => 'Not available in Privacy View.' ) ), json_decode( $out( $broken ), true ), $broken );
		}
		// What is flushed before the end is held, and what is cleaned is gone; the end codes the rest once.
		$set->setValue( null, array( 'action' => 'zprep_remakes_list', 'uid' => self::ACCOUNT ) );
		$this->assertSame( '', $out( 'Riley Example', PHP_OUTPUT_HANDLER_START ) );
		$this->assertSame( '', $out( '', PHP_OUTPUT_HANDLER_CLEAN ) );
		$this->assertSame( '', $out( '{"success":true,"data":{"remakes":', PHP_OUTPUT_HANDLER_FLUSH ) );
		$this->assertSame( '{"success":true,"data":{"remakes":[],"can_manage":false,"mode":"team"}}', $out( '[]}}' ) );
		$this->assertSame( 'later', $out( 'later' ) );
		// A refusal's words are coded too, and a reply to anything else says nothing.
		$this->assertStringNotContainsString( 'Riley', json_encode( ZPREP_Privacy_View::code_reply( 'zprep_compute_cuts', array( 'message' => 'Riley Example is waiting' ), self::ACCOUNT, false ) ) );
		$this->assertSame( array(), ZPREP_Privacy_View::code_reply( 'zprep_lookup', array( 'customer' => 'Riley Example' ), self::ACCOUNT ) );
	}

	public function test_for_everybody_else_nothing_changes(): void {
		$jordans = $this->saved();
		$this->assign( self::JORDAN, $jordans );
		$plain = $this->ask( 'ajax_remakes_list', self::JORDAN );
		$this->assertSame( array( 'remakes', 'can_manage', 'mode', 'reasons', 'colors', 'widths' ), array_keys( $plain[2] ) );
		$this->assertSame( 'Jordan', $plain[2]['remakes'][0]['assignee_name'] );
		$this->assertArrayNotHasKey( 'mine', $plain[2]['remakes'][0] );
		$this->assertTrue( ZPREP_Privacy_View::sees( $jordans, self::SAM ), 'this rule is about tests alone' );
		$this->assertTrue( ZPREP_Privacy_View::may_take( 'est:1001', self::SAM ) );
	}
}
