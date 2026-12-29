<?php
/**
 * The requests that read a photo, what each person's page offers them, and a customer's job that is really a test.
 *
 *   - a handwritten order is read for whoever may make one, a run's sheet for whoever may work that job; never for the
 *     shared device or an account in Privacy View; nothing is saved, and nothing is asked when nothing could read;
 *   - panels read from a photo are saved only with the person's word that they compared them;
 *   - the page draws a button only for what the server will let that person do;
 *   - who sends shop orders is saved by a form of its own, which names neither the shared device nor such an account;
 *   - a job that Jobs marks as somebody's test is out of the shop's list, its search and its plans, and opens only for the
 *     two; when Jobs cannot say, every job is an ordinary one.
 *
 * @package Zorderz\Tests
 */

require_once __DIR__ . '/support/prep-shop-doubles.php';

final class PrepPhotoDeskTest extends ZPrepSh_Case {

	const ORDER = array( 'ZPREP_Photo_Desk', 'ajax_order' );
	const RUN   = array( 'ZPREP_Photo_Desk', 'ajax_run' );
	/** A picture's address, as the page sends one; what is in it does not matter where the hub is a stand-in. */
	const PICTURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	/** @var array the requests the hub was sent, or the questions Jobs was asked. */
	private $asked = array();
	/** @var bool[] each time billing's lists were read: with the invoices? */
	private $read = array();

	private function hub( $answer = null ): void {
		$this->asked             = array();
		ZPREP_Photo_Reader::$hub = function ( int $uid, array $req ) use ( $answer ) {
			$this->asked[] = array( $uid, $req['kind'] );
			return null !== $answer ? $answer : ( 'order' === $req['kind']
				? array( 'kind' => 'order', 'rows' => array( array( 'area' => 'other', 'qty' => 3, 'width' => 12, 'height' => 24, 'cut_mark' => false, 'uncertain' => false ) ), 'notes' => array() )
				: array( 'kind' => 'run', 'panels' => array( array( 'h' => 12, 'w' => 24, 'qty' => 2 ) ) ) );
		};
	}

	private static function photos( int $n = 1 ): array {
		return array( 'images' => (string) json_encode( array_fill( 0, $n, self::PICTURE ) ) );
	}

	/* ── a handwritten order ────────────────────────────────────────────── */

	public function test_who_may_have_an_order_read(): void {
		$this->open_prep();
		$this->lets( array( self::JORDAN, self::RILEY, self::DEVICE, self::ACCOUNT ) );
		$this->hub();
		$got = array();
		foreach ( array( self::ALEX, self::JORDAN, self::SAM, self::RILEY, self::DEVICE, self::CASEY, self::ACCOUNT, 0 ) as $uid ) {
			$r           = $this->ask( self::ORDER, $uid, self::photos() );
			$got[ $uid ] = $r[0] ? 'read' : $r[1];
		}
		$this->assertSame( array( self::ALEX => 'read', self::JORDAN => 'read', self::SAM => 403, self::RILEY => 403, self::DEVICE => 403, self::CASEY => 'read', self::ACCOUNT => 403, 0 => 403 ), $got );
		$this->assertSame( array( self::ALEX, self::JORDAN, self::CASEY ), array_column( $this->asked, 0 ), 'nobody else\'s photo left the site' );
		$this->assertStringContainsString( 'An administrator can add you', $this->ask( self::ORDER, self::SAM, self::photos() )[2]['message'] );
		$this->assertSame( 403, $this->ask( self::ORDER, self::ALEX, self::photos(), 'bad' )[1], 'the page\'s own nonce' );
	}

	public function test_a_reading_answers_with_rows_and_saves_nothing(): void {
		$this->hub();
		$r = $this->ask( self::ORDER, self::ALEX, self::photos( 5 ) );
		$this->assertSame( array( true, 3, 12.0, 24.0, '(3) 12 x 24', '' ), array( $r[0], $r[2]['rows'][0]['qty'], $r[2]['rows'][0]['width'], $r[2]['rows'][0]['height'], $r[2]['rows'][0]['read_as'], $r[2]['rows'][0]['question'] ) );
		$this->assertSame( array( 'hub', 'Read by the hub.' ), array( $r[2]['reader']['via'], $r[2]['reader']['said'] ) );
		$this->assertSame( array(), $this->db->get_results( 'SELECT * FROM wp_zprep_remakes', ARRAY_A ) );

		$this->hub( array( 'kind' => 'order', 'rows' => array(), 'notes' => array() ) );
		$this->assertStringContainsString( 'no pieces with a count were found', $this->ask( self::ORDER, self::ALEX, self::photos() )[2]['message'] );
		$this->hub( array( 'sent' => false, 'why' => 'asleep' ) );
		$this->assertSame( 'The photo could not be read. The site’s Ai is not set up. The hub did not answer: it may be asleep or off. An administrator can check Zorderz → Ai usage. Type the order in instead.', $this->ask( self::ORDER, self::ALEX, self::photos() )[2]['message'] );
	}

	public function test_no_photo_and_nobody_to_read_one(): void {
		$this->hub();
		foreach ( array( array(), array( 'images' => '[]' ), array( 'images' => 'x' ), array( 'images' => json_encode( array( 'https://example.com/page.jpg' ) ) ) ) as $post ) {
			$this->assertStringStartsWith( 'No photo came through', $this->ask( self::ORDER, self::ALEX, $post )[2]['message'] );
		}
		$this->assertSame( array(), $this->asked );
		ZPREP_Photo_Reader::$hub = null;
		$this->assertSame( 'Reading a photo needs the site’s Ai or a hub of your own, and neither is set up here. Type the order in instead.', $this->ask( self::ORDER, self::ALEX, self::photos() )[2]['message'] );
	}

	/* ── a run's sheet ──────────────────────────────────────────────────── */

	public function test_a_runs_sheet_is_read_for_whoever_may_work_that_job(): void {
		$this->open_prep();
		$this->hub();
		$job = array( 'lead_id' => 77, 'source_job' => '1001' );
		$r   = $this->ask( self::RUN, self::JORDAN, self::photos() + $job );
		$this->assertSame( array( true, array( array( 'h' => 12.0, 'w' => 24.0, 'qty' => 2, 'label' => '', 'check' => false ) ) ), array( $r[0], $r[2]['panels'] ) );

		// Somebody who only holds an assignment: that job, and no other.
		$this->assertSame( 403, $this->ask( self::RUN, self::RILEY, self::photos() + $job )[1] );
		ZPREP_Assignments::create( self::ALEX, self::RILEY, 'lead:77', 'Example Co' );
		$this->assertTrue( $this->ask( self::RUN, self::RILEY, self::photos() + $job )[0] );
		$this->assertSame( 403, $this->ask( self::RUN, self::RILEY, self::photos() + array( 'lead_id' => 78, 'source_job' => '1002' ) )[1] );
		$this->assertSame( array( 403, 403 ), array( $this->ask( self::RUN, self::DEVICE, self::photos() + $job )[1], $this->ask( self::RUN, self::ACCOUNT, self::photos() + $job )[1] ) );
		$this->assertCount( 2, $this->asked );

		$this->hub( array( 'kind' => 'run', 'panels' => array() ) );
		$this->assertStringContainsString( 'no panels were found', $this->ask( self::RUN, self::JORDAN, self::photos() + $job )[2]['message'] );
		$this->hub( array( 'sent' => false, 'why' => 'busy' ) );
		$this->assertStringEndsWith( 'Type the measurements instead.', $this->ask( self::RUN, self::JORDAN, self::photos() + $job )[2]['message'] );
	}

	/** The word that somebody compared them is asked for by the server too. */
	public function test_panels_from_a_photo_are_saved_only_when_compared(): void {
		$post = array( 'lead_id' => 77, 'source_job' => '1001', 'name' => 'North side', 'panels' => json_encode( array( array( 'h' => 12, 'w' => 24, 'qty' => 2 ) ) ) );
		$held = $this->ask( 'ajax_section_save', self::JORDAN, $post + array( 'source' => 'photo' ) );
		$this->assertSame( array( false, 'These panels were read from a photo. Check each one against the photo, tick that you did, then save.' ), array( $held[0], $held[2]['message'] ) );
		$this->assertSame( array(), ZPREP_Sections::for_job( 77, '1001' ) );
		$this->assertTrue( $this->ask( 'ajax_section_save', self::JORDAN, $post + array( 'source' => 'photo', 'photo_checked' => '1' ) )[0] );
		$this->assertTrue( $this->ask( 'ajax_section_save', self::JORDAN, $post )[0], 'typed by hand: as before' );
		$this->assertCount( 2, ZPREP_Sections::for_job( 77, '1001' ) );
	}

	/* ── the page ───────────────────────────────────────────────────────── */

	private function page( int $uid ): array {
		$GLOBALS['zdz_test_current_user'] = $uid;
		$app  = new ZPREP_App();
		$call = static function ( string $m, array $a = array() ) use ( $app ) {
			$f = new ReflectionMethod( 'ZPREP_App', $m );
			$f->setAccessible( true );
			return $f->invokeArgs( $app, $a );
		};
		$out = array( $call( 'localized_data' ), $call( 'body_html', array( $uid ) ) );
		$GLOBALS['zdz_test_current_user'] = 0;
		return $out;
	}

	/** The buttons and boxes a page has, by the ids the script looks for. */
	private static function parts( string $html ): array {
		return array_values( array_filter( array( 'remakes-btn', 'internal-btn', 'shop-btn', 'atc-match', 'search' ), static function ( $id ) use ( $html ) { return false !== strpos( $html, 'id="zprep-w-' . $id . '"' ); } ) );
	}

	public function test_with_no_roll_listed_the_page_says_so_and_an_administrator_is_shown_where(): void {
		$this->open_prep();
		$this->lets( array( self::JORDAN ), self::SAM );
		$this->hub();
		$this->assertStringNotContainsString( 'zprep-w-no-roll', $this->page( self::ALEX )[1], 'the shop has rolls' );
		$had = $GLOBALS['zdz_test_options']['zprep_settings'];
		$GLOBALS['zdz_test_options']['zprep_settings'] = array();
		foreach ( array( self::ALEX => true, self::JORDAN => false ) as $uid => $link ) {
			$html = $this->page( $uid )[1];
			$this->assertStringContainsString( 'No roll is set up yet.', $html );
			$this->assertSame( $link, false !== strpos( $html, 'page=zprep-settings' ) );
		}
		$GLOBALS['zdz_test_options']['zprep_settings'] = $had;
	}

	public function test_each_person_is_offered_what_they_may_do(): void {
		$this->open_prep();
		$this->lets( array( self::JORDAN ), self::SAM );
		$this->hub();
		list( $d, $html ) = $this->page( self::ALEX );
		$this->assertSame( array( true, 'manager', array( 'photo' => true, 'runPhoto' => true, 'sends' => false, 'takes' => true, 'to' => 'Sam' ), false ), array( $d['canManage'], $d['queueMode'], $d['shop'], $d['user']['privacy_view'] ) );
		$this->assertSame( array( 'remakes-btn', 'internal-btn', 'atc-match', 'search' ), self::parts( $html ) );

		list( $d, $html ) = $this->page( self::JORDAN );
		$this->assertSame( array( false, array( 'photo' => true, 'runPhoto' => true, 'sends' => true, 'takes' => false, 'to' => 'Sam' ) ), array( $d['canManage'], $d['shop'] ) );
		$this->assertSame( '', $d['internal']['reportUrl'], 'the page that shows money is not theirs' );
		$this->assertSame( array( 'shop-btn', 'search' ), self::parts( $html ) );
		$this->assertStringContainsString( '>Order from a photo</button>', $html );

		list( $d, $html ) = $this->page( self::SAM );
		$this->assertSame( array( null, false, true, array( 'search' ) ), array( $d['internal'], $d['shop']['photo'], $d['shop']['takes'], self::parts( $html ) ), 'named to take orders: no form for it' );

		// Nothing can read a photo: the button says what is left, and no photo is offered.
		ZPREP_Photo_Reader::$hub = null;
		list( $d, $html ) = $this->page( self::JORDAN );
		$this->assertSame( array( false, false, true ), array( $d['shop']['photo'], $d['shop']['runPhoto'], $d['shop']['sends'] ) );
		$this->assertStringContainsString( '>Send an order</button>', $html );
	}

	public function test_the_account_in_privacy_view_gets_the_list_and_test_orders(): void {
		$this->open_prep();
		$this->hub();
		list( $d, $html ) = $this->page( self::ACCOUNT );
		$this->assertSame( array( false, 'team', false, true ), array( $d['canManage'], $d['queueMode'], $d['user']['is_admin'], $d['user']['privacy_view'] ), 'an administrator by role, and here none' );
		$this->assertSame( array( 'photo' => false, 'runPhoto' => false, 'sends' => true, 'takes' => false, 'to' => 'your administrator' ), $d['shop'] );
		$this->assertSame( array( array( array( 'key' => ZPREP_Settings::TEST_PURPOSE, 'label' => 'Test (Privacy View)', 'customer' => false ) ), '' ), array( $d['internal']['purposes'], $d['internal']['reportUrl'] ) );
		$this->assertSame( array( 'shop-btn' ), self::parts( $html ) );
		$this->assertStringContainsString( '>Make a test order</button>', $html );
		$this->assertStringNotContainsString( 'Alex', json_encode( $d ) . $html, 'its administrator is not named to it' );

		$GLOBALS['zdz_test_options'][ ZPREP_Privacy_View::MODE_OPTION ] = 'off';
		list( $d, $html ) = $this->page( self::ACCOUNT );
		$this->assertSame( array( null, false, array() ), array( $d['internal'], $d['shop']['sends'], self::parts( $html ) ), 'Prep is not open to it' );
	}

	/* ── who sends shop orders: the form ────────────────────────────────── */

	private function save_people( int $uid, array $post, string $nonce = 'test-nonce' ): string {
		if ( ! zprepio_doubles_are_live( 'check_admin_referer' ) || basename( (string) ( new ReflectionFunction( 'wp_safe_redirect' ) )->getFileName() ) !== 'prep-shop-doubles.php' ) {
			$this->markTestSkipped( 'another test file defined the form functions first' );
		}
		$GLOBALS['zdz_test_current_user'] = $uid;
		$_POST                            = $post;
		$_REQUEST                         = array( '_wpnonce' => $nonce );
		try {
			ZPREP_Shop_Admin::save();
		} catch ( ZPrepIo_Stop $stop ) {
			return $stop->getMessage();
		} finally {
			$_POST    = array();
			$_REQUEST = array();
			$GLOBALS['zdz_test_current_user'] = 0;
		}
		return 'it went on';
	}

	public function test_the_form_names_people_and_never_an_account_that_may_not(): void {
		$GLOBALS['zdz_test_user_caps'] = array( self::ALEX => array( 'manage_options' ) );
		$names = array( 'router' => (string) self::ACCOUNT, 'people' => array( (string) self::JORDAN, (string) self::JORDAN, (string) self::DEVICE, (string) self::ACCOUNT, '-3', 'x' ) );
		$this->assertSame( 'Not allowed.', $this->save_people( self::CASEY, $names ), 'a manager by role is no administrator of the site' );
		$this->assertSame( 'bad nonce', $this->save_people( self::ALEX, $names, 'stale' ) );
		$this->assertArrayNotHasKey( ZPREP_Photo_Order::OPT_PEOPLE, $GLOBALS['zdz_test_options'] );

		$this->assertStringContainsString( 'zprep_photo_saved=1', $this->save_people( self::ALEX, $names ) );
		$this->assertSame( array( array( self::JORDAN ), 0 ), array( $GLOBALS['zdz_test_options'][ ZPREP_Photo_Order::OPT_PEOPLE ], $GLOBALS['zdz_test_options'][ ZPREP_Photo_Order::OPT_ROUTER ] ) );
		$this->save_people( self::ALEX, array( 'router' => (string) self::SAM ) );
		$this->assertSame( array( array(), self::SAM ), array( $GLOBALS['zdz_test_options'][ ZPREP_Photo_Order::OPT_PEOPLE ], $GLOBALS['zdz_test_options'][ ZPREP_Photo_Order::OPT_ROUTER ] ), 'nobody ticked is nobody, not "not set"' );

		$GLOBALS['zdz_test_current_user'] = self::ALEX;
		ob_start();
		ZPREP_Shop_Admin::render_section();
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<option value="3"\s+selected[^>]*>Sam<\/option>/', $html );
		foreach ( array( 'Shop tablet', 'Blake', 'Riley' ) as $never ) {
			$this->assertStringNotContainsString( $never, $html, $never );
		}
		$this->assertStringContainsString( 'never sent to the model gateway', $html );
		$GLOBALS['zdz_test_current_user'] = self::CASEY;
		ob_start();
		ZPREP_Shop_Admin::render_section();
		$this->assertSame( '', ob_get_clean() );
	}

	/* ── a customer's job that is a test ────────────────────────────────── */

	/** Jobs says that lead 71, billing estimate 5001 and the number 1003 are the account's tests. */
	private function jobs_marks_tests(): void {
		$this->asked           = array();
		ZPREP_Test_Jobs::$jobs = function ( array $keys ): array {
			$this->asked[] = $keys;
			return array(
				'lead'   => array_intersect_key( array( '71' => self::ACCOUNT ), array_flip( $keys['lead'] ) ),
				'fb_id'  => array_intersect_key( array( '5001' => self::ACCOUNT ), array_flip( $keys['fb_id'] ) ),
				'fb_num' => array_intersect_key( array( '1003' => self::ACCOUNT ), array_flip( $keys['fb_num'] ) ),
			);
		};
		ZPREP_Test_Jobs::flush();
	}

	public function test_a_test_job_is_in_the_twos_list_and_nobody_elses(): void {
		$this->jobs_marks_tests();
		$cards = array(
			array( 'lead_id' => 70, 'customer' => 'Example Co', 'estimate_number' => '1000' ),
			array( 'lead_id' => 71, 'customer' => 'Example Co', 'estimate_number' => '1001' ),
			array( 'lead_id' => 0, 'customer' => 'Example Co', 'estimate_number' => '2002', 'billing_source' => 'invoice', 'billing_estimateid' => '5001' ),
			array( 'lead_id' => 0, 'customer' => 'Example Co', 'estimate_number' => '1003' ),
		);
		$approved = array( array( 'estimate_number' => '1003', 'estimate_id' => '5001' ), array( 'estimate_number' => '1000', 'estimate_id' => '5002' ) );
		$left     = 0;
		$seen     = function ( int $uid ) use ( $cards, $approved, &$left ): array {
			return array_map( static function ( $c ) { return $c['estimate_number'] . ( empty( $c['test'] ) ? '' : ' test' ); }, ZPREP_Test_Jobs::cards( $cards, $approved, $uid, $left ) );
		};
		$this->assertSame( array( '1000' ), $seen( self::JORDAN ) );
		$this->assertSame( 3, $left );
		$this->assertSame( array( '1000' ), $seen( self::ROBIN ), 'another administrator is not one of the two' );
		$this->assertSame( array( '1000', '1001 test', '2002 test', '1003 test' ), $seen( self::ALEX ) );
		$this->assertSame( array( '1000', '1001 test', '2002 test', '1003 test' ), $seen( self::ACCOUNT ) );
		$this->assertCount( 1, $this->asked, 'asked once a request' );
		$this->assertSame( array( array( '70', '71' ), array( '5002', '5001' ), array( '1001' ) ), array( $this->asked[0]['lead'], $this->asked[0]['fb_id'], $this->asked[0]['fb_num'] ), 'by lead and billing id; by number only where no id is known, and never by an invoice\'s' );

		$this->assertSame( array( 70 ), array_column( ZPREP_Test_Jobs::leads( array( array( 'id' => 70 ), array( 'id' => 71 ) ), self::JORDAN, $left ), 'id' ) );
		$this->assertSame( array( '5002' ), array_column( ZPREP_Test_Jobs::estimates( array( array( 'id' => '5002' ), array( 'id' => '5001' ) ), self::JORDAN, $left ), 'id' ) );

		// A number no approved estimate has: Jobs' word counts for a card, unless billing was not read.
		$one = array( array( 'lead_id' => 70, 'customer' => 'Example Co', 'estimate_number' => '1003' ) );
		$this->assertSame( array(), ZPREP_Test_Jobs::cards( $one, array(), self::JORDAN, $left ) );
		$this->assertSame( $one, ZPREP_Test_Jobs::cards( $one, null, self::JORDAN, $left ), 'a real estimate\'s id would be missing too' );
		$bare = array( array( 'lead_id' => 70, 'customer' => 'Example Co', 'estimate_number' => '' ) );
		$this->assertSame( $bare, ZPREP_Test_Jobs::cards( $bare, array( array( 'estimate_number' => '', 'estimate_id' => '5001' ) ), self::JORDAN, $left ), 'a test with no number is not every card with none' );
	}

	/** billing's lists, as documents() gives them; $this->read counts the times they are read. */
	private function billing( ?array $estimates, array $invoices = array() ): void {
		$this->read               = array();
		ZPREP_Test_Jobs::$billing = function ( bool $with_invoices ) use ( $estimates, $invoices ): ?array {
			$this->read[] = $with_invoices;
			return null === $estimates ? null : array( 'estimates' => $estimates, 'invoices' => $invoices );
		};
		ZPREP_Test_Jobs::flush();
	}

	/** A job opened by a document's number: the estimate's own id decides, so a real job is never refused for a number it shares. */
	public function test_a_number_alone_refuses_nobody(): void {
		$this->jobs_marks_tests();
		$whose = static function ( string $key, int $lead = 0 ): int { return ZPREP_Test_Jobs::of_job( $lead, $key ); };
		$this->billing( array( '1003' => '5001', '1000' => '5002' ) );
		$this->assertSame( array( 0, array() ), array( $whose( '1000' ), $this->read ), 'Jobs names no test with this number: billing is not read' );
		$this->assertSame( array( self::ACCOUNT, self::ACCOUNT, self::ACCOUNT ), array( $whose( '1003' ), $whose( 'est:1003' ), $whose( '1003', 70 ) ) );
		$this->assertSame( array( true, true, false ), $this->read, 'with a lead the number is an estimate\'s' );
		$this->assertSame( array( false, true ), array( ZPREP_Test_Jobs::open_to( self::JORDAN, 0, '1003' ), ZPREP_Test_Jobs::open_to( self::ALEX, 0, '1003' ) ) );
		$this->assertSame( 403, $this->ask( 'ajax_section_list', self::JORDAN, array( 'source_job' => '1003' ) )[1] );
		$this->assertTrue( is_wp_error( ZPREP_Assignments::create( self::ALEX, self::SAM, 'est:1003', 'Example Co' ) ) );

		$this->billing( array( '1003' => '5001' ), array( '1003' => '5002' ) );
		$this->assertSame( array( 0, self::ACCOUNT ), array( $whose( '1003' ), $whose( '1003', 70 ) ), 'an invoice\'s number counts by the estimate it was made from' );
		$this->billing( array( '1003' => '5001' ), array( '1003' => '0' ) );
		$this->assertSame( 0, $whose( '1003' ), 'an invoice made from no estimate' );
		$this->billing( array( '1003' => '5002' ) );
		$this->assertSame( 0, $whose( '1003' ), 'the shop\'s own estimate with that number' );
		foreach ( array( array(), null ) as $unknown ) {
			$this->billing( $unknown );
			$this->assertSame( 0, $whose( '1003' ), 'no id is known: the number alone decides nothing' );
		}
		foreach ( array( '', '0', 'est:', 'est:x', '1003 ', 'remake:1003', '01J8ZQ4T7M0000000000000001' ) as $odd ) {
			$this->billing( array( '1003' => '5001' ) );
			$this->assertSame( '1003' === trim( $odd ) ? self::ACCOUNT : 0, $whose( $odd ), $odd );
		}
	}

	/** What is marked cut or measured on a test is kept under its lead, so a real job whose invoice has the same number is untouched. */
	public function test_a_tests_records_are_its_own(): void {
		$this->jobs_marks_tests();
		$this->billing( array( '1003' => '5001' ), array( '1003' => '5002' ) ); // the shop's own invoice has the test's number
		$rows  = array( 'measurements' => json_encode( array( array( 'kind' => 'custom', 'qty' => 1, 'width_in' => 12, 'height_in' => 24, 'shape' => 'rectangle', 'color' => 'grey' ) ) ) );
		$panel = array( 'name' => 'North side', 'color' => 'grey', 'run_length_in' => '24', 'run_height_in' => '12', 'panels' => json_encode( array( array( 'h' => 12, 'w' => 24, 'qty' => 1 ) ) ) );
		$keys  = function (): array {
			return array_map( function ( string $t ): array { return array_column( $this->db->get_results( "SELECT DISTINCT job_key FROM wp_zprep_$t ORDER BY job_key", ARRAY_A ), 'job_key' ); }, array( 'cut' => 'cut_state', 'sections' => 'sections' ) );
		};
		$test = array( 'lead_id' => 71, 'source_job' => '1003' );
		$real = array( 'source_job' => '1003' );
		$left = static function ( array $r ): array { return array_column( $r[2]['cut_state']['remaining'] ?? array(), 'class' ); };
		$this->assertTrue( $this->ask( 'ajax_section_save', self::ALEX, $panel + $test )[0] );
		$this->assertSame( array( 'bench', 'field' ), $left( $this->ask( 'ajax_compute_cuts', self::ALEX, $rows + $test ) ), 'its plan holds what was measured for it' );
		$this->assertSame( array( 'cut' => array( 'lead:71' ), 'sections' => array( 'lead:71' ) ), $keys() );
		$this->assertCount( 1, $this->ask( 'ajax_section_list', self::ALEX, $test )[2]['sections'] );
		$this->assertSame( array(), $this->ask( 'ajax_section_list', self::JORDAN, $real )[2]['sections'], 'the real job has none' );
		$this->assertSame( array( 'bench' ), $left( $this->ask( 'ajax_compute_cuts', self::JORDAN, $rows + $real ) ) );
		$this->assertSame( array( 'est:1003', 'lead:71' ), $keys()['cut'] );
	}

	/** The notes of a test job are read only for the two, whatever number the page sends beside them. */
	public function test_the_notes_of_a_test_job_are_the_twos(): void {
		$this->jobs_marks_tests();
		$this->billing( array( '1003' => '5001' ) );
		$note = "=== ZDZ Measurements - FULL MEASUREMENTS ===\nCustomer: Example Co\nEstimate #: %s\n\n1. Lamp [12\" x 24\"] x 2\n";
		$open = function ( int $uid, string $number, int $lead = 70 ) use ( $note ): string {
			$r = $this->ask( 'ajax_parse_measurements', $uid, array( 'lead_id' => $lead, 'source_job' => '1000', 'customer' => json_encode( array( 'name' => 'Example Co', 'estimate_number' => '1000' ) ), 'notes' => addslashes( (string) json_encode( array( sprintf( $note, $number ) ) ) ) ) ); // as WordPress hands a request over
			return (string) ( $r[2]['message'] ?? 'read' );
		};
		$no = 'No measurement notes found.';
		$this->assertSame( array( $no, $no ), array( $open( self::JORDAN, '1003' ), $open( self::CASEY, '1003' ) ), 'the note names a test\'s estimate' );
		$this->assertNotSame( $no, $open( self::ALEX, '1003' ) );
		$this->assertNotSame( $no, $open( self::JORDAN, '1000' ), 'the shop\'s own job' );
		$this->assertSame( 'This job is not open to you.', $open( self::JORDAN, '1000', 71 ) );
	}

	/** A search by name finds a lead whose notes name a test's estimate: left out as its card is. */
	public function test_a_search_leaves_out_a_lead_whose_estimate_is_a_test(): void {
		$this->jobs_marks_tests();
		$lead  = static function ( int $id, string $n ): array { return array( 'id' => $id, 'meta' => array( 'estimate_number' => $n ) ); };
		$found = array( $lead( 70, '1003' ), $lead( 72, '1000' ), $lead( 73, '' ), $lead( 71, '1005' ) );
		$left  = 0;
		$ids   = function ( int $uid ) use ( &$found, &$left ): array { return array_column( ZPREP_Test_Jobs::leads( $found, $uid, $left ), 'id' ); };
		$this->billing( array( '1003' => '5001' ) );
		$this->assertSame( array( array( 72, 73 ), array( 70, 72, 73, 71 ), array( false, false ) ), array( $ids( self::JORDAN ), $ids( self::ALEX ), $this->read ) );
		$this->billing( array() );
		$this->assertSame( array( 72, 73 ), $ids( self::JORDAN ), 'no approved estimate has it: as Jobs named it' );
		$this->billing( array( '1003' => '5002' ) );
		$this->assertSame( array( 70, 72, 73 ), $ids( self::JORDAN ), 'the shop\'s own estimate' );
		$this->billing( null );
		$this->assertSame( array( 70, 72, 73 ), $ids( self::JORDAN ), 'billing did not answer: only the lead decides' );
		$found = array( $lead( 72, '1000' ) );
		$this->billing( array( '1003' => '5001' ) );
		$this->assertSame( array( array( 72 ), array() ), array( $ids( self::JORDAN ), $this->read ), 'real leads: billing is not read' );
	}

	public function test_a_test_job_opens_only_for_the_two(): void {
		$this->jobs_marks_tests();
		$this->hub();
		$job  = array( 'lead_id' => 71, 'source_job' => '1001' );
		$rows = array( 'measurements' => json_encode( array( array( 'kind' => 'custom', 'qty' => 1, 'width_in' => 12, 'height_in' => 24, 'shape' => 'rectangle', 'color' => 'grey' ) ) ), 'use_leftovers' => '1' );
		$do   = function ( int $uid ) use ( $job, $rows ): array {
			$out = array();
			foreach ( array( 'ajax_compute_cuts' => $rows, 'ajax_section_list' => array(), 'ajax_section_save' => array( 'panels' => '[]' ) ) as $handler => $post ) {
				$r                                  = $this->ask( $handler, $uid, $post + $job );
				$out[ str_replace( 'ajax_', '', $handler ) ] = $r[0] ? 'yes' : $r[1];
			}
			$out['photo'] = $this->ask( self::RUN, $uid, self::photos() + $job )[1];
			return $out;
		};
		$this->assertSame( array( 'compute_cuts' => 403, 'section_list' => 403, 'section_save' => 403, 'photo' => 403 ), $do( self::JORDAN ) );
		$this->assertSame( array( 403, 403 ), array( $do( self::ROBIN )['compute_cuts'], $do( self::CASEY )['section_list'] ), 'other managers too' );
		$GLOBALS['zdz_test_prep_usage'] = array();
		$mine                           = $do( self::ALEX );
		$this->assertSame( array( 'yes', 'yes', 'yes' ), array_slice( array_values( $mine ), 0, 3 ) );
		$this->assertSame( array(), $GLOBALS['zdz_test_prep_usage'], 'a test is counted in no usage' );

		// It is finished here, never in the CRM; and only the two can be given it.
		$sent = $this->ask( 'ajax_sync_crm', self::ALEX, $job + array( 'body' => 'done' ) );
		$this->assertSame( array( 403, 'A test job is not sent to the CRM.' ), array( $sent[1], $sent[2]['message'] ) );
		$no = ZPREP_Assignments::create( self::ALEX, self::SAM, 'lead:71', 'Example Co' );
		$this->assertTrue( is_wp_error( $no ) );
		$this->assertSame( 0, ZPREP_Assignments::assignee_of( 'lead:71' ) );
		$this->assertFalse( is_wp_error( ZPREP_Assignments::create( self::ALEX, self::SAM, 'lead:70', 'Example Co' ) ) );
	}

	/** Without Jobs, when it fails, or when it says something odd: ordinary jobs, and the log holds no job. */
	public function test_when_jobs_cannot_say_every_job_is_ordinary(): void {
		$this->assertSame( 0, ZPREP_Test_Jobs::of_job( 71, '' ), 'no Jobs here' );
		$asked                 = 0;
		ZPREP_Test_Jobs::$jobs = static function () use ( &$asked ) { $asked++; throw new RuntimeException( 'lead 71' ); };
		ZPREP_Test_Jobs::flush();
		$log = (string) tempnam( sys_get_temp_dir(), 'zprepsh' );
		$was = array( ini_get( 'log_errors' ), ini_get( 'error_log' ) );
		ini_set( 'log_errors', '1' );
		ini_set( 'error_log', $log );
		$this->assertTrue( ZPREP_Test_Jobs::open_to( self::JORDAN, 71, '' ) );
		$this->assertTrue( ZPREP_Test_Jobs::open_to( self::JORDAN, 72, 'lead:72' ) );
		ini_set( 'log_errors', (string) $was[0] );
		ini_set( 'error_log', (string) $was[1] );
		$said = (string) file_get_contents( $log );
		unlink( $log );
		$this->assertSame( array( 1, 1 ), array( $asked, substr_count( $said, 'Prep [test jobs]' ) ), 'asked once, said once' );
		$this->assertStringNotContainsString( '71', $said );
		foreach ( array( null, 'yes', array( 'lead' => 'x' ), array( 'lead' => array( '71' => -2 ) ) ) as $odd ) {
			ZPREP_Test_Jobs::$jobs = static function () use ( $odd ) { return $odd; };
			ZPREP_Test_Jobs::flush();
			$this->assertSame( 0, ZPREP_Test_Jobs::of_job( 71, '' ), json_encode( $odd ) );
		}
		$asked                 = 0;
		ZPREP_Test_Jobs::$jobs = static function () use ( &$asked ) { $asked++; return array(); };
		ZPREP_Test_Jobs::flush();
		ZPREP_Test_Jobs::owners( array( 0, -1, '', 'x', null, '7e2', array() ), array( '01J8ZQ4T7M0000000000000001' ) );
		$this->assertSame( 0, $asked, 'what is no number of a lead or an estimate is not asked about' );
	}
}
