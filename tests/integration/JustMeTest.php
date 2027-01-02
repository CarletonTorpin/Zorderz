<?php
/**
 * What one person who works alone does without a second pair of eyes, against a real database and as two requests in the same
 * moment: the password as a second way in, one job of a whole estimate, a payment noted, a job finished.
 *
 * "In the same moment" is made by hand: when the request at hand takes its lock, the other one has just finished.
 *
 * @package Zorderz\Tests
 */

final class JustMeTest extends ZDZ_Database_Case {

	const RIGHT = 'river lamp spoon cedar';

	public function set_up() {
		parent::set_up();
		add_filter( 'send_auth_cookies', '__return_false' );
		update_option( ZDZ_Password_Signin::OPTION, '1' );
	}

	/* ------------------------------------------------------------ one at a time */

	public function test_a_second_request_waits_its_turn_and_gives_up_without_doing_anything(): void {
		$did = array();
		$got = ZDZ_One_At_A_Time::with( 'here', static function () use ( &$did ) {
			$did[] = 'first';
			$did[] = ZDZ_One_At_A_Time::with( 'here', static function () use ( &$did ) { $did[] = 'never'; return 'in'; }, 'busy', 0.1 );
			$did[] = ZDZ_One_At_A_Time::with( 'elsewhere', static function () { return 'in'; }, 'busy', 0.1 );
			return 'done';
		} );
		$this->assertSame( array( 'done', array( 'first', 'busy', 'in' ) ), array( $got, $did ) );
		try {
			ZDZ_One_At_A_Time::with( 'here', static function () { throw new RuntimeException( 'broke' ); } );
			$this->fail( 'it was swallowed' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'broke', $e->getMessage() );
		}
		$this->assertSame( 'in', ZDZ_One_At_A_Time::with( 'here', static function () { return 'in'; }, 'busy', 0.0 ), 'given back, also by one that broke' );
		$this->put( 'options', array( 'option_name' => ZDZ_One_At_A_Time::ROW . md5( 'left' ), 'option_value' => ( time() - 60 ) . ':dead', 'autoload' => 'no' ) );
		$this->assertSame( 'in', ZDZ_One_At_A_Time::with( 'left', static function () { return 'in'; }, 'busy', 0.0 ), 'one that died a minute ago holds nothing' );
		$this->assertSame( '0', (string) $this->value( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE %s", $GLOBALS['wpdb']->esc_like( ZDZ_One_At_A_Time::ROW ) . '%' ), 'and nothing stays behind' );
	}

	/** Runs $other once, at the moment this request takes a lock. */
	private function as_the_lock_is_taken( callable $other ): void {
		$once = null;
		$once = static function ( $sql ) use ( &$once, $other ) {
			if ( 0 === strpos( ltrim( (string) $sql ), 'INSERT IGNORE INTO' ) ) {
				remove_filter( 'query', $once );
				$other();
			}
			return $sql;
		};
		add_filter( 'query', $once );
	}

	/* ------------------------------------------------------------ the password */

	private function sign_in( string $email, $pw, string $type = 'application/json', string $origin = '' ): WP_REST_Response {
		wp_set_current_user( 0 );
		$r = new WP_REST_Request( 'POST', '/' . ZDZ_REST_NS . '/password/sign-in' );
		$r->set_header( 'Content-Type', $type );
		if ( '' !== $origin ) {
			$r->set_header( 'Origin', $origin );
		}
		if ( 'application/json' === $type ) {
			$r->set_body( (string) wp_json_encode( array( 'email' => $email, 'password' => $pw ) ) );
		} else {
			$r->set_body_params( array( 'email' => $email, 'password' => $pw ) );
		}
		return rest_do_request( $r );
	}

	private function with_password( string $name, string $role = 'administrator', string $pw = self::RIGHT ): WP_User {
		$uid = $this->person( $name, $role );
		wp_set_password( $pw, $uid );
		return get_userdata( $uid );
	}

	public function test_the_right_one_opens_it_and_every_wrong_one_reads_the_same(): void {
		$sam = $this->with_password( 'Alex Reed' );
		$no  = $this->sign_in( $sam->user_email, 'some other words entirely' );
		$this->assertSame( array( 401, 'wrong' ), array( $no->get_status(), $no->get_data()['code'] ) );
		$this->assertSame( $no->get_data(), $this->sign_in( 'nobody@example.com', self::RIGHT )->get_data(), 'an address without an account' );
		$this->assertSame( 0, get_current_user_id() );
		$yes = $this->sign_in( strtoupper( $sam->user_email ), ' ' . self::RIGHT . ' ' );
		$this->assertSame( array( 200, true, (int) $sam->ID ), array( $yes->get_status(), $yes->get_data()['success'], get_current_user_id() ) );
		foreach ( array( array( 'x' ), null, '', str_repeat( 'a', 9000 ) ) as $odd ) {
			$this->assertSame( 400, $this->sign_in( $sam->user_email, $odd )->get_status() );
		}
		$weak = $this->with_password( 'Robin Hale', 'administrator', 'Password12345678' );
		$this->assertSame( array( 403, 'weak', 0 ), array( $this->sign_in( $weak->user_email, 'Password12345678' )->get_status(), $this->sign_in( $weak->user_email, 'Password12345678' )->get_data()['code'], get_current_user_id() ), 'an old easy one does not open it' );
		update_option( ZDZ_Password_Signin::OPTION, '0' );
		$this->assertSame( 403, $this->sign_in( $sam->user_email, self::RIGHT )->get_status(), 'nor any while it is off' );
	}

	/** WordPress's own pages keep a backslash before ' and ", and weigh it at wp-login.php. One password opens both doors, wherever it was set. */
	public function test_a_password_with_a_quote_opens_both_doors(): void {
		$pw  = 'don\'t forget the "blue" ladder';
		$sam = $this->with_password( 'Alex Reed', 'administrator', wp_slash( $pw ) );
		$this->assertSame( 200, $this->sign_in( $sam->user_email, $pw )->get_status(), 'set on the profile page' );
		$pat = $this->with_password( 'Robin Hale', 'administrator', $pw );
		$this->assertSame( 200, $this->sign_in( $pat->user_email, $pw )->get_status(), 'set by a program' );
		$new = 'it\'s the third shelf on the left';
		wp_set_current_user( $sam->ID );
		$r = new WP_REST_Request( 'POST', '/' . ZDZ_REST_NS . '/password/set' );
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( (string) wp_json_encode( array( 'password' => $new ) ) );
		$this->assertSame( true, ZDZ_Password_Signin::rest_set( $r )->get_data()['success'] );
		$this->assertInstanceOf( WP_User::class, wp_authenticate( $sam->user_login, wp_slash( $new ) ), 'as wp-login.php asks' );
		$this->assertSame( 200, $this->sign_in( $sam->user_email, $new )->get_status() );
		$this->assertSame( 401, $this->sign_in( $sam->user_email, 'its the third shelf on the left' )->get_status() );
	}

	/** A form cannot send JSON; a script can, and WordPress lets a script of any site ask with cookies: so the page's own address counts too. */
	public function test_a_form_or_a_script_on_another_page_signs_nobody_in(): void {
		$sam = $this->with_password( 'Alex Reed' );
		foreach ( array( 'https://other.example.net', 'https://blog.example.org', 'http://example.org:8080', 'null' ) as $from ) {
			$this->assertSame( array( 400, 0 ), array( $this->sign_in( $sam->user_email, self::RIGHT, 'application/json', $from )->get_status(), get_current_user_id() ), $from );
		}
		$this->assertSame( 200, $this->sign_in( $sam->user_email, self::RIGHT, 'application/json', home_url() )->get_status(), 'the app\'s own page' );
		foreach ( array( 'application/x-www-form-urlencoded', 'multipart/form-data', 'text/plain' ) as $type ) {
			$this->assertSame( array( 400, 0 ), array( $this->sign_in( $sam->user_email, self::RIGHT, $type )->get_status(), get_current_user_id() ), $type );
		}
	}

	public function test_ten_wrong_ones_and_the_door_rests_also_for_the_right_one(): void {
		$sam = $this->with_password( 'Alex Reed' );
		for ( $i = 0; $i < ZDZ_Password_Signin::TRIES; $i++ ) {
			$this->assertSame( 401, $this->sign_in( $sam->user_email, "wrong words number {$i} here" )->get_status(), "try {$i}" );
		}
		$this->assertSame( array( 429, 429 ), array( $this->sign_in( $sam->user_email, 'one more of the wrong' )->get_status(), $this->sign_in( $sam->user_email, self::RIGHT )->get_status() ) );
		$other = $this->with_password( 'Robin Hale' );
		$this->assertSame( 200, $this->sign_in( $other->user_email, self::RIGHT )->get_status(), 'somebody else is not kept out' );
		$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
		$owner                  = $this->sign_in( $sam->user_email, self::RIGHT )->get_status();
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		$this->assertSame( 200, $owner, 'nor the owner by a stranger\'s guesses, from where the owner is' );
	}

	public function test_guesses_from_everywhere_shut_it_for_everybody(): void {
		$sam = $this->with_password( 'Alex Reed' );
		$key = self::call( 'ZDZ_Password_Signin', 'count_key', 'all:' . $sam->user_email );
		set_transient( $key, ZDZ_Password_Signin::ALL - 1, 900 );
		$this->assertSame( array( 401, 429, 429 ), array( $this->sign_in( $sam->user_email, 'the hundredth of them all' )->get_status(), $this->sign_in( $sam->user_email, 'the one after that one' )->get_status(), $this->sign_in( $sam->user_email, self::RIGHT )->get_status() ) );
	}

	/** While a right one is weighed, other requests count theirs: only the row changes, not what this request remembers. */
	public function test_a_right_one_does_not_take_back_what_others_counted(): void {
		$sam    = $this->with_password( 'Alex Reed' );
		$key    = self::call( 'ZDZ_Password_Signin', 'count_key', 'ip:' . self::call( 'ZDZ_Password_Signin', 'connection' ) );
		$others = static function ( $ok ) use ( $key ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = '39' WHERE option_name = %s", '_transient_' . $key ) );
			return $ok;
		};
		add_filter( 'check_password', $others );
		$this->assertSame( 200, $this->sign_in( $sam->user_email, self::RIGHT )->get_status() );
		$this->assertSame( '38', (string) $this->value( "SELECT option_value FROM {$GLOBALS['wpdb']->options} WHERE option_name = %s", '_transient_' . $key ) );
	}

	public function test_whom_wordpress_keeps_out_this_door_keeps_out(): void {
		$sam = $this->with_password( 'Alex Reed' );
		add_filter( 'wp_authenticate_user', static function () { return new WP_Error( 'blocked', 'This account is blocked.' ); } );
		$no = $this->sign_in( $sam->user_email, self::RIGHT );
		$this->assertSame( array( 401, 'wrong', 0 ), array( $no->get_status(), $no->get_data()['code'], get_current_user_id() ) );
	}

	/** A password kept from before WordPress 6.8 is weighed faster than a new one, and than an address nobody has: then a second one is weighed with it. */
	public function test_an_old_kind_of_password_takes_as_long(): void {
		global $wpdb;
		$old = $this->with_password( 'Robin Hale' );
		require_once ABSPATH . WPINC . '/class-phpass.php';
		$wpdb->update( $wpdb->users, array( 'user_pass' => ( new PasswordHash( 8, true ) )->HashPassword( 'river lamp spoon cedar' ) ), array( 'ID' => $old->ID ) );
		clean_user_cache( $old->ID );
		$n = 0;
		add_filter( 'check_password', static function ( $ok ) use ( &$n ) { $n++; return $ok; } );
		$this->sign_in( 'nobody@example.com', 'some other words entirely' );
		$nobody = $n;
		$this->sign_in( $old->user_email, 'some other words entirely' );
		$this->assertSame( array( 1, 2 ), array( $nobody, $n - $nobody ) );
		$this->assertSame( 200, $this->sign_in( $old->user_email, self::RIGHT )->get_status(), 'and it still opens' );
	}

	/** Many at once: each reads how many there were before any of them has been weighed. */
	public function test_tries_sent_in_one_moment_are_each_counted(): void {
		$sam  = $this->with_password( 'Alex Reed' );
		$deep = 0;
		$seen = array();
		$more = null;
		$more = function ( $ok ) use ( &$deep, &$seen, $sam ) {   // while one is weighed the next one comes in
			if ( $deep < 30 ) {
				$deep++;
				$seen[] = $this->sign_in( $sam->user_email, "wrong words number {$deep} here" )->get_status();
			}
			return $ok;
		};
		add_filter( 'check_password', $more );
		$this->sign_in( $sam->user_email, 'the first of the wrong ones' );
		remove_filter( 'check_password', $more );
		$this->assertSame( array( ZDZ_Password_Signin::TRIES, 1 ), array( $deep, count( array_keys( $seen, 429, true ) ) ), 'the eleventh is not weighed: ' . implode( ' ', $seen ) );
	}

	public function test_right_ones_do_not_use_up_an_offices_connection(): void {
		$sam = $this->with_password( 'Alex Reed' );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->assertSame( 200, $this->sign_in( $sam->user_email, self::RIGHT )->get_status() );
		}
		$key = self::call( 'ZDZ_Password_Signin', 'count_key', 'ip:' . self::call( 'ZDZ_Password_Signin', 'connection' ) );
		$this->assertSame( 0, (int) get_transient( $key ) );
	}

	/* ------------------------------------------------------------ the apps' own requests */

	private function ask( int $uid, string $action, string $nonce, array $post ): array {
		return $this->page_asks( $uid, $action, $nonce, $post );
	}

	private function estimate( int $by, array $more = array() ): int {
		return $this->put( 'zest_estimates', $more + array( 'customer_name' => 'Morgan Example', 'customer_email' => 'morgan@example.com', 'items_json' => '[{"description":"Shelf","unit_price":100,"quantity":2}]', 'rejected_json' => '[]', 'notes' => '', 'input_text' => '', 'doc_type' => 'estimate', 'status' => 'accepted', 'created_by' => $by, 'created_at' => gmdate( 'Y-m-d H:i:s' ) ) );
	}

	private function whole( int $uid, int $estimate ): array {
		return $this->ask( $uid, 'zjob_create_from_estimate', ZJOB_NONCE, array( 'whole' => 1, 'assigned_user_id' => $uid, 'estimate_id' => $estimate, 'estimate_num' => 'E-1', 'customer_name' => 'Morgan Example', 'lines_json' => '[{"description":"Shelf","quantity":2,"unit_price":100},{"description":"Paint the door","quantity":1,"unit_price":80}]' ) );
	}

	private function job( array $row ): int {
		return $this->put( substr( ZJOB_DB::table(), strlen( $GLOBALS['wpdb']->prefix ) ), $row );
	}

	private function jobs( int $estimate ): int {
		return (int) $this->value( 'SELECT COUNT(*) FROM ' . ZJOB_DB::table() . ' WHERE estimate_id = %d', $estimate );
	}

	public function test_a_whole_estimate_is_one_job_however_often_it_is_pressed(): void {
		$me = $this->person( 'Alex Reed', 'administrator' );
		update_option( 'zjob_solo_operator', 1 );
		$one = $this->estimate( $me );
		$a   = $this->whole( $me, $one );
		$b   = $this->whole( $me, $one );
		$this->assertTrue( $a[0], (string) wp_json_encode( $a ) );
		$this->assertSame( array( false, 'job_there', $a[1]['id'], 1 ), array( $b[0], $b[1]['message'], $b[1]['id'], $this->jobs( $one ) ) );
		$this->assertStringContainsString( "2 × Shelf\nPaint the door", ZJOB_Jobs::get( $a[1]['id'] )['notes'] );

		$two   = $this->estimate( $me );
		$other = 0;
		$this->as_the_lock_is_taken( function () use ( $two, $me, &$other ) { $other = $this->job( array( 'estimate_id' => $two, 'assigned_user_id' => $me, 'created_by' => $me, 'status' => 'open', 'component' => 'other', 'customer_name' => 'Morgan Example', 'notes' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) ); } );
		$c = $this->whole( $me, $two );
		$this->assertSame( array( false, 'job_there', $other, 1 ), array( $c[0], $c[1]['message'] ?? '', $c[1]['id'] ?? 0, $this->jobs( $two ) ), 'the other phone was a moment faster' );
	}

	public function test_a_payment_is_noted_once(): void {
		$me = $this->person( 'Alex Reed', 'administrator' );
		$es = $this->estimate( $me );
		$in = $this->ask( $me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) );
		$this->assertTrue( $in[0], (string) wp_json_encode( $in ) );
		$pay  = function ( $amount, string $how = 'check' ) use ( $me, $es ) { return $this->ask( $me, 'zest_invoice_paid', ZEST_NONCE, array( 'id' => $es, 'amount' => $amount, 'method' => $how ) ); };
		$kept = function () use ( $in ) { return array( (int) $this->value( 'SELECT COUNT(*) FROM ' . ZEST_DB::payments_table() . ' WHERE invoice_id = %d', $in[1]['id'] ), (float) $this->value( 'SELECT amount_paid FROM ' . ZEST_DB::invoices_table() . ' WHERE id = %d', $in[1]['id'] ) ); };
		foreach ( array( '', '0', '-5', '0.001', 'abc', '1e999', '200.01' ) as $odd ) {
			$this->assertFalse( $pay( $odd )[0], "'$odd'" );
		}
		$this->assertSame( array( 0, 0.0 ), $kept() );
		$this->assertTrue( $pay( '50' )[0] );
		$half = $this->ask( $me, 'zest_invoice_paid', ZEST_NONCE, array( 'id' => $es, 'amount' => 50, 'method' => 'check', 'owed' => 200 ) );   // the same check on the tablet, whose page still says 200 to come
		$this->assertSame( array( false, 'moved', array( 1, 50.0 ) ), array( $half[0], $half[1]['code'], $kept() ) );
		$this->assertStringContainsString( '150.00', $half[1]['message'] );
		$this->as_the_lock_is_taken( static function () use ( $in ) { ZEST_Doc_Renderer::record_payment( (int) $in[1]['id'], 150, 'cash' ); } );
		$late = $pay( '150' );
		$this->assertSame( array( false, array( 2, 200.0 ) ), array( $late[0], $kept() ), 'pressed on two devices: ' . wp_json_encode( $late ) );
		$this->assertStringContainsString( 'paid already', $late[1]['message'] );
		$this->assertSame( 'paid', $this->value( 'SELECT status FROM ' . ZEST_DB::invoices_table() . ' WHERE id = %d', $in[1]['id'] ) );
		$them = $this->person( 'Robin Hale', 'zdz_sales', 'RH' );
		$this->assertFalse( $this->ask( $them, 'zest_invoice_paid', ZEST_NONCE, array( 'id' => $es, 'amount' => 1 ) )[0], 'and not by somebody who keeps no invoices' );
	}

	public function test_no_part_of_a_yen_and_an_estimate_that_changed_is_said(): void {
		$me = $this->person( 'Alex Reed', 'administrator' );
		update_option( 'zdz_business_profile', array( 'locale' => array( 'currency' => 'JPY' ) ) + (array) get_option( 'zdz_business_profile' ) );
		ZDZ_Business_Profile::flush();
		$es = $this->estimate( $me, array( 'items_json' => '[{"description":"Shelf","unit_price":500,"quantity":1}]' ) );
		$id = (int) $this->ask( $me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) )[1]['id'];
		$this->assertFalse( $this->ask( $me, 'zest_invoice_paid', ZEST_NONCE, array( 'id' => $es, 'amount' => '0.4' ) )[0] );
		$this->assertFalse( ZEST_Own_Invoice::facts( $id, (array) ZEST_Access::row( $es ) )['moved'] );
		$GLOBALS['wpdb']->update( ZEST_DB::estimates_table(), array( 'items_json' => '[{"description":"Shelf","unit_price":500,"quantity":2}]' ), array( 'id' => $es ) );
		$this->assertTrue( ZEST_Own_Invoice::facts( $id, (array) ZEST_Access::row( $es ) )['moved'], 'one more shelf: the invoice is for one' );
	}

	public function test_an_invoice_goes_where_it_was_read_and_once(): void {
		$me   = $this->person( 'Alex Reed', 'administrator' );
		$es   = $this->estimate( $me );
		$went = array();
		ZEST_Own_Mail::$mailer = static function ( $to, $subject, $body ) use ( &$went ) { $went[] = array( $to, $subject, $body ); return true; };
		try {
			$this->ask( $me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) );
			$look = $this->ask( $me, 'zest_invoice_preview', ZEST_NONCE, array( 'id' => $es ) );
			$this->assertSame( array( true, 'morgan@example.com', array() ), array( $look[0], $look[1]['to'], $went ) );
			$this->assertStringContainsString( '200.00', $look[1]['text'] );
			$GLOBALS['wpdb']->update( ZEST_DB::estimates_table(), array( 'customer_email' => 'other@example.com' ), array( 'id' => $es ) );
			$no = $this->ask( $me, 'zest_invoice_send', ZEST_NONCE, array( 'id' => $es, 'to' => $look[1]['to'] ) );
			$this->assertSame( array( false, 'other_address', array() ), array( $no[0], $no[1]['code'], $went ) );
			$yes = $this->ask( $me, 'zest_invoice_send', ZEST_NONCE, array( 'id' => $es, 'to' => 'other@example.com' ) );
			$two = $this->ask( $me, 'zest_invoice_send', ZEST_NONCE, array( 'id' => $es, 'to' => 'other@example.com' ) );
			$this->assertSame( array( true, false, 'just_sent', array( 'other@example.com' ) ), array( $yes[0], $two[0], $two[1]['code'], array_column( $went, 0 ) ) );
			$them = $this->person( 'Robin Hale', 'zdz_sales', 'RH' );
			$this->assertFalse( $this->ask( $them, 'zest_invoice_preview', ZEST_NONCE, array( 'id' => $es ) )[0] );
		} finally {
			ZEST_Own_Mail::$mailer = null;
		}
	}

	/** Nobody typed a name: the email address alone sends it, and a name that comes with it goes on the invoice that has none. */
	public function test_an_estimate_without_a_name_is_sent_and_its_invoice_gets_the_first_name(): void {
		$me = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_option( 'zjob_solo_operator', 1 );
		$name = function ( int $es ) { return (string) $this->value( 'SELECT customer_name FROM ' . ZEST_DB::invoices_table() . ' WHERE id = %d', (int) ZEST_Access::row( $es )['converted_invoice_id'] ); };
		foreach ( array( '' => '', 'Riley Example' => 'Riley Example' ) as $typed => $kept ) {
			$es = $this->estimate( $me, array( 'customer_name' => '', 'customer_email' => '' ) );
			$this->assertTrue( $this->ask( $me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) )[0] );
			$got = $this->ask( $me, 'zest_sheet_email', ZEST_NONCE, array( 'id' => $es, 'email' => 'riley@example.com' ) + ( '' !== $typed ? array( 'name' => $typed ) : array() ) );
			$this->assertTrue( $got[0], (string) wp_json_encode( $got[1] ) );
			$this->assertSame( $kept, $name( $es ) );
			$look = $this->ask( $me, 'zest_invoice_preview', ZEST_NONCE, array( 'id' => $es ) );
			$this->assertSame( 'riley@example.com', $look[1]['to'] );
			$this->assertStringStartsWith( '' !== $kept ? 'Hello Riley Example,' : 'Hello,', $look[1]['text'] );
		}
		$call = function ( string $n ) use ( $me, $es, $name ): array {
			$this->ask( $me, 'zest_sheet_customer', ZEST_NONCE, array( 'id' => $es, 'seen' => ZEST_Sheet_Customer::print_of( (array) ZEST_Access::row( $es ) ), 'name' => $n ) );
			return array( (string) ZEST_Access::row( $es )['customer_name'], $name( $es ) );
		};
		$this->assertSame( array( 'Casey Example', 'Casey Example' ), $call( 'Casey Example' ), 'one person, and money still to come: the invoice says what its estimate says' );
		update_option( 'zjob_solo_operator', 0 );
		$this->assertSame( array( 'Lee Example', 'Casey Example' ), $call( 'Lee Example' ), 'on a team an invoice that has a name keeps the one it was made or sent with' );
		update_option( 'zjob_solo_operator', 1 );
		$this->assertTrue( $this->ask( $me, 'zest_invoice_paid', ZEST_NONCE, array( 'id' => $es, 'amount' => 200, 'method' => 'cash' ) )[0] );
		$this->assertSame( array( 'Morgan Example', 'Casey Example' ), $call( 'Morgan Example' ), 'and one that is paid stays as it was' );
	}

	public function test_only_a_job_nobody_handed_over_closes_itself(): void {
		update_option( 'zjob_solo_operator', 1 );
		update_option( ZJOB_Rules::OPTION, array( 'finish_photos' => 0 ) );
		$me     = $this->person( 'Alex Reed', 'administrator' );
		$helper = $this->person( 'Robin Hale', 'zdz_sales' );
		$job    = function ( int $by, int $for ) { return $this->job( array( 'assigned_user_id' => $for, 'created_by' => $by, 'status' => 'in_progress', 'component' => 'other', 'customer_name' => 'Morgan Example', 'notes' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) ); };
		$mine   = $job( $me, $me );
		$handed = $job( $me, $helper );
		$a      = $this->ask( $me, 'zjob_worker_complete', ZJOB_NONCE, array( 'id' => $mine ) );
		$b      = $this->ask( $helper, 'zjob_worker_complete', ZJOB_NONCE, array( 'id' => $handed ) );
		$this->assertSame( array( true, 'done', true, 'pending_close' ), array( $a[0], $a[1]['status'] ?? $a, $b[0], $b[1]['status'] ?? $b ) );
		$this->assertStringStartsWith( 'single_party_attested', ZJOB_Jobs::get( $mine )['assurance_level'] );
	}

	/** Finished from the camera's question: it closes when Undo is over, and nobody is told to sign it off. */
	public function test_it_closes_itself_from_the_cameras_question_too(): void {
		update_option( 'zjob_solo_operator', 1 );
		$me     = $this->person( 'Alex Reed', 'administrator' );
		$helper = $this->person( 'Robin Hale', 'zdz_sales' );
		$at     = gmdate( 'Y-m-d H:i:s' );
		foreach ( array( array( $me, 'done' ), array( $helper, 'pending_close' ) ) as $case ) {
			$job = $this->job( array( 'assigned_user_id' => $case[0], 'created_by' => $me, 'status' => 'pending_close', 'worker_done_at' => $at, 'component' => 'other', 'customer_name' => 'Morgan Example', 'notes' => '', 'created_at' => $at, 'updated_at' => $at ) );
			ZJOB_Ask_Finished::tell( $job, $case[0], $at );
			$this->assertSame( $case[1], ZJOB_Jobs::get( $job )['status'] );
		}
	}

	/** "Just me" asks for no photo of the work. With a team somebody signs it off, so the rule is there again; a number the business chose stays. */
	public function test_the_photo_rule_comes_back_with_a_team(): void {
		delete_option( ZJOB_Rules::OPTION );
		ZDZ_Home_Start::choose( 'alone' );
		$this->assertSame( 0, ZJOB_Jobs::min_finish_photos() );
		ZDZ_Home_Start::choose( 'team' );
		$this->assertSame( 1, ZJOB_Jobs::min_finish_photos() );
		update_option( ZJOB_Rules::OPTION, array( 'finish_photos' => 0, 'soon_days' => 3 ) );
		ZDZ_Home_Start::choose( 'alone' );
		ZDZ_Home_Start::choose( 'team' );
		$this->assertSame( array( 'finish_photos' => 0, 'soon_days' => 3 ), get_option( ZJOB_Rules::OPTION ), 'nobody else\'s 0' );
	}

	/* ------------------------------------------------------------ the day, and who is here */

	private function day_notes( int $uid ): array {
		wp_set_current_user( $uid );
		return array_column( ZDZ_Home_Start::day( $uid, time() )['notes'], 'text', 'key' );
	}

	public function test_the_day_asks_for_no_invoice_that_is_not_this_sites_to_make(): void {
		$me = $this->person( 'Alex Reed', 'administrator' );
		$pv = $this->person( 'Test Account', 'zdz_sales' );
		$of = function ( array $more ) use ( $me ) {
			$es = $this->estimate( $me, $more );
			$this->job( array( 'estimate_id' => $es, 'assigned_user_id' => $me, 'created_by' => $me, 'status' => 'done', 'component' => 'other', 'customer_name' => 'Morgan Example', 'notes' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		};
		$of( array( 'pv_test' => $pv ) );
		$this->assertArrayNotHasKey( 'to_bill', $this->day_notes( $me ), 'a test estimate of an account in Privacy View' );
		$of( array( 'billing_doc_id' => '778' ) );
		$this->assertArrayNotHasKey( 'to_bill', $this->day_notes( $me ), 'an estimate of a billing system that is not connected any more: its sheet offers no invoice either' );
		$of( array() );
		$this->assertArrayHasKey( 'to_bill', $this->day_notes( $me ) );
		update_option( ZEST_Docs_Gate::URL_OPTION, 'https://docs.example.com' );
		ZEST_Docs_Gate::$secret = 'example-secret-0123456789-abcdefghij';
		ZEST_Docs_Gate::$key    = base64_encode( str_repeat( "\x01", 32 ) );
		ZEST_Docs_Gate::flush_creds();
		update_option( ZEST_Desk::MODE, 'on' );
		update_option( ZEST_Desk::SINCE, '2026-12-01' );
		try {
			$this->assertTrue( ZEST_Desk::on() );
			$this->assertArrayNotHasKey( 'to_bill', $this->day_notes( $me ), 'the Document desk makes them' );
			$this->assertNotContains( 'owed', array_column( ZDZ_Home_Start::day( $me, time() )['tiles'], 'key' ), 'and knows what is owed on them' );
		} finally {
			ZEST_Docs_Gate::$secret = ZEST_Docs_Gate::$key = null;
			ZEST_Docs_Gate::flush_creds();
		}
	}

	private function day_open( int $uid ): array {
		wp_set_current_user( $uid );
		return array_column( ZDZ_Home_Start::day( $uid, time() )['notes'], 'open', 'key' );
	}

	/** Home, Jobs and My next lead to the thing to do: where its time is set, where it is finished, and its invoice. */
	public function test_home_and_jobs_lead_to_the_very_thing_to_do(): void {
		$me = $this->person( 'Alex Reed', 'administrator' );
		wp_set_current_user( $me );
		ZDZ_Home_Start::choose( 'alone' );
		$es  = $this->estimate( $me, array( 'status' => 'created' ) );
		$say = $this->day_open( $me );
		$this->assertSame( array( 'tab' => 'open', 'estimate_id' => $es, 'do' => 'send' ), $say['to_send'] ?? $say );
		$more = $this->estimate( $me, array( 'status' => 'created' ) );
		$this->assertSame( array( 'tab' => 'open' ), $this->day_open( $me )['to_send'], 'of two, the list' );
		$GLOBALS['wpdb']->delete( ZEST_DB::estimates_table(), array( 'id' => $more ) );

		$job = (int) $this->whole( $me, $es )[1]['id'];
		$pid = ZJOB_Home_Day::project_of( $es );
		$this->assertNotSame( '', $pid );
		$this->assertSame( array( 'bucket' => 'present', 'project_id' => $pid, 'set_time' => $job ), $this->day_open( $me )['no_time'] );
		$roll = $this->ask( $me, 'zjob_estimate_rollup', ZJOB_NONCE, array( 'estimate_id' => $es ) );
		$this->assertSame( array( $pid, 1 ), array( $roll[1]['project_id'], $roll[1]['total'] ) );

		$this->assertTrue( $this->ask( $me, 'zjob_set_status', ZJOB_NONCE, array( 'id' => $job, 'status' => 'in_progress', 'expected' => 'open' ) )[0] );
		$visit = ZDZ_Home_Start::day( $me, time() )['visit'];
		$this->assertSame( array( 'Finish', array( 'project_id' => $pid, 'bucket' => 'present', 'finish' => $job ) ), array( $visit['then']['label'] ?? '', $visit['then']['open'] ?? null ) );
		$this->assertTrue( $this->ask( $me, 'zjob_worker_complete', ZJOB_NONCE, array( 'id' => $job ) )[0] );

		$this->assertSame( array( 'estimate_id' => $es, 'do' => 'bill' ), $this->day_open( $me )['to_bill'] );
		$card = function ( string $bucket ) use ( $me ): array { return array_column( $this->ask( $me, 'zjob_list', ZJOB_NONCE, array( 'bucket' => $bucket ) )[1]['jobs'], 'to_bill', 'id' ); };
		$this->assertSame( array( array( $job => $es ), array() ), array( $card( 'present' ), $card( 'past' ) ), 'it stays in sight until it has its invoice' );
		update_option( 'zjob_solo_operator', 0 );
		$this->assertSame( array( array(), array( $job => $es ) ), array( $card( 'present' ), $card( 'past' ) ), 'a team finds it where finished work is' );
		update_option( 'zjob_solo_operator', 1 );
		$this->assertTrue( $this->ask( $me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) )[0] );
		$this->assertSame( array( array(), array( $job => 0 ) ), array( $card( 'present' ), $card( 'past' ) ) );
		$own = ZEST_Sheet::own_invoice( (array) ZEST_Access::row( $es ) );
		$this->assertSame( home_url( '/?zest_inv=' . $own['id'] ), $own['url'], 'the invoice itself' );
		update_option( 'zjob_solo_operator', 0 );
		$this->assertStringContainsString( 'zdz_docs=1', ZEST_Sheet::own_invoice( (array) ZEST_Access::row( $es ) )['url'] );
	}

	/** Who recorded the customer's yes is for the business: the customer's own papers do not say it. */
	public function test_the_customer_does_not_read_who_recorded_the_yes(): void {
		$me = $this->person( 'Alex Reed', 'administrator' );
		$es = $this->estimate( $me, array( 'status' => 'created', 'notes' => 'Leave it by the door.' ) );
		$this->assertTrue( $this->ask( $me, 'zest_mark_accepted', ZEST_NONCE, array( 'id' => $es ) )[0] );
		$this->assertStringContainsString( 'recorded by', (string) ZEST_Access::row( $es )['notes'], 'it is kept' );
		$this->ask( $me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) );
		$papers = array( ZEST_Doc_Renderer::render_estimate( $es ), ZEST_Doc_Renderer::render_invoice( (int) ZEST_Access::row( $es )['converted_invoice_id'] ) );
		foreach ( $papers as $html ) {
			$this->assertStringContainsString( 'Leave it by the door.', $html );
			$this->assertStringNotContainsString( 'recorded by', $html );
		}
		$own = static function () { return array( 'estimate' => array( 'accepted_by_line' => 'Agreed with {initials} on {date}' ) ); };
		update_option( ZDZ_Doc_Conventions::OPTION, $own() );
		ZDZ_Doc_Conventions::flush();
		$this->assertSame( 'Agreed with AR on 1/5/2027', ZEST_Accept_Record::kept_inside( 'Agreed with AR on 1/5/2027' ), 'a business that wrote its own words for it wants them read' );
	}

	public function test_what_is_only_for_one_person_ends_with_the_second(): void {
		foreach ( get_users( array( 'fields' => 'ID' ) ) as $id ) {
			if ( 1 !== (int) $id ) {
				wp_delete_user( (int) $id );
			}
		}
		wp_set_current_user( 1 );
		$this->assertTrue( ZDZ_Home_Start::asks( 1 ), 'a new site is asked' );
		$kept = $GLOBALS['wp_filter']['zdz_home_has_work'];
		unset( $GLOBALS['wp_filter']['zdz_home_has_work'] );
		$this->assertFalse( ZDZ_Home_Start::asks( 1 ), 'the new theme beside apps from before: they cannot say that there is work' );
		$GLOBALS['wp_filter']['zdz_home_has_work'] = $kept;
		$visit = ZSCH_Appointments::create( 1, array( 'title' => 'Visit', 'start_local' => '2027-03-01 09:00', 'end_local' => '2027-03-01 10:00', 'time_zone' => 'UTC', 'owner_id' => 1 ) );
		$this->assertNotEmpty( $visit['success'] ?? null, (string) wp_json_encode( $visit ) );
		$this->assertFalse( ZDZ_Home_Start::asks( 1 ), 'one with a visit on its calendar is at work' );
		ZDZ_Home_Start::choose( 'alone' );
		$days = static function ( int $uid ): int { return (int) ( apply_filters( 'auth_cookie_expiration', 14 * DAY_IN_SECONDS, $uid, true ) / DAY_IN_SECONDS ); };
		$this->assertSame( 14, $days( 1 ) );
		$robin = $this->person( 'Robin Hale', 'administrator' );
		$this->assertSame( array( 3, 3 ), array( $days( 1 ), $days( $robin ) ) );
		$job = array( 'status' => 'in_progress', 'component' => 'other', 'customer_name' => 'Morgan Example', 'notes' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
		$his = $this->job( array( 'assigned_user_id' => $robin, 'created_by' => 1 ) + $job );
		wp_set_current_user( 1 );
		$this->assertSame( array( 'Robin Hale', '' ), array( ZJOB_Job_Sheet::reply( ZJOB_Jobs::get( $his ), 1 )['does'], ZJOB_Job_Sheet::reply( ZJOB_Jobs::get( $his ), 1 )['handed'] ), 'who does it is said when it is somebody else' );
		update_option( ZJOB_Rules::OPTION, array( 'finish_photos' => 0 ) );
		$own = $this->job( array( 'assigned_user_id' => $robin, 'created_by' => $robin ) + $job );
		$this->assertSame( 'done', $this->ask( $robin, 'zjob_worker_complete', ZJOB_NONCE, array( 'id' => $own ) )[1]['status'] );
		$this->assertStringNotContainsString( 'the one person', ZJOB_Jobs::get( $own )['attestation_reason'] );
		ZDZ_Home_Start::choose( 'team' );   // "I have a team now"
		$this->assertSame( array( false, true, 'team' ), array( ZDZ_Home_Start::alone(), ZDZ_Home_Start::day_on(), get_option( ZDZ_Home_Start::CHOICE ) ) );
	}

	public function test_whoever_lacks_an_app_takes_it_off_nobodys_home(): void {
		$alex  = $this->person( 'Alex Reed', 'administrator' );
		$robin = $this->person( 'Robin Hale', 'administrator' );
		add_filter( 'zdz_withheld_apps', static function ( $ids, $uid ) use ( $robin ) { return (int) $uid === $robin ? array_merge( (array) $ids, array( 'hours' ) ) : $ids; }, 10, 2 );
		wp_set_current_user( $alex );
		ZDZ_Home_Start::choose( 'alone' );
		wp_set_current_user( $robin );
		$r = new WP_REST_Request( 'POST', '/' . ZDZ_REST_NS . '/home/apps' );
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( wp_json_encode( array( 'apps' => array( 'jobs', 'estimate-creator' ), 'day' => true ) ) );
		$this->assertSame( 200, rest_do_request( $r )->get_status() );
		$this->assertSame( array( 'jobs', 'estimate-creator', 'hours' ), ZDZ_Home_Start::apps() );
	}

	public function test_what_is_there_is_not_asked_for_and_the_clock_still_is(): void {
		$alex = $this->person( 'Alex Reed', 'administrator' );
		$this->person( 'Robin Hale', 'zdz_sales' );
		wp_set_current_user( $alex );
		add_filter( 'zdz_model_for', static function () { return 'example-model-1'; } );
		$this->assertTrue( ZDZ_Home_Start::ai_ready(), 'the list said "Needs an Ai key" with one in place' );
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 0 );
		update_option( ZDZ_Home_Start::APPS, array( 'jobs', 'scheduler' ) );
		$this->assertTrue( ZDZ_Site_Clock::page_needs( $alex ), 'the apps were chosen without the day: nothing else on home says it' );
		update_option( ZDZ_Home_Start::DAY, '1' );
		$this->assertFalse( ZDZ_Site_Clock::page_needs( $alex ), 'with the day it is a part of "Fill it all in"' );
		$this->assertContains( 'clock', array_column( array_filter( ZDZ_Home_Start::day( $alex, time() )['steps'], static function ( $s ) { return ! $s['done']; } ), 'key' ) );
	}

	public function test_a_setup_file_opens_the_second_way_in_on_a_new_site_only(): void {
		delete_option( ZDZ_Password_Signin::OPTION );
		$this->person( 'Robin Hale', 'administrator' );
		$file = array( 'zorderz_data_bundle' => array( 'format_version' => 1, 'source_url' => '', 'zorderz_version' => '2.2.0', 'made_with' => 'A setup page' ), 'options' => array( ZDZ_Password_Signin::OPTION => '1' ) );
		ZDZ_Data_Portability::import_bundle( $file, array( 'dry_run' => false ) );
		$this->assertFalse( ZDZ_Password_Signin::on(), 'a team' );
		foreach ( get_users( array( 'fields' => 'ID' ) ) as $id ) {
			if ( 1 !== (int) $id ) {
				wp_delete_user( (int) $id );
			}
		}
		ZDZ_Data_Portability::import_bundle( $file, array( 'dry_run' => false ) );
		$this->assertTrue( ZDZ_Password_Signin::on(), 'one person, and nothing said yet' );
	}

	/* ------------------------------------------------------------ what differs from one business to the next */

	/** The day, the clock, how far ahead it books, and when it opens are the business's, never this file's. */
	public function test_the_day_and_a_jobs_times_follow_the_business(): void {
		$me = $this->person( 'Alex Reed', 'administrator' );
		wp_set_current_user( $me );
		$was = (array) get_option( 'zdz_business_profile' );
		$at  = strtotime( '+30 days 15:30 UTC' );
		$v   = ZSCH_Appointments::create( $me, array( 'title' => 'Boiler check', 'start_local' => gmdate( 'Y-m-d H:i', $at ), 'end_local' => gmdate( 'Y-m-d H:i', $at + 3600 ), 'time_zone' => 'UTC', 'owner_id' => $me ) );
		$this->assertNotEmpty( $v['success'] ?? null, (string) wp_json_encode( $v ) );
		$say = static function ( array $locale ) use ( $was, $me ): array {
			update_option( 'zdz_business_profile', array( 'locale' => $locale ) + $was );
			ZDZ_Business_Profile::flush();
			$n = ZDZ_Home_Start::day( $me, time() )['visit'] ?? array();
			return array( $n['name'] ?? '', $n['day'] ?? '', $n['time'] ?? '' );
		};
		$this->assertSame( array( 'Boiler check', gmdate( 'l, F j', $at ), '3:30 pm' ), $say( array( 'country' => 'US' ) ), 'a month ahead, and said' );
		$this->assertSame( array( 'Boiler check', gmdate( 'l j F', $at ), '15:30' ), $say( array( 'country' => 'FR', 'locale' => 'fr_FR' ) ) );
		update_option( ZSCH_Visits::OPTION, array( 'ahead_days' => 21 ) );
		$this->assertSame( '', $say( array( 'country' => 'US' ) )[0], 'a business that books three weeks ahead' );

		$this->assertSame( array( 'usual' => '08:00', 'step' => 30, 'usual_min' => 60 ), ZJOB_AJAX::usual_visit() );
		update_option( ZSCH_Visits::OPTION, array( 'times' => array( 'step_minutes' => 15, 'first' => '10:00', 'last' => '19:00' ), 'kinds' => array( 'install' => array( 'minutes' => 90 ) ) ) );
		$this->assertSame( array( 'usual' => '10:00', 'step' => 15, 'usual_min' => 90 ), ZJOB_AJAX::usual_visit() );
	}

	public function test_what_the_business_does_is_no_password_and_the_question_counts_its_own_apps(): void {
		update_option( 'zdz_business_profile', array( 'identity' => array( 'trading_name' => 'Morgan Example', 'industry' => 'beekeeping' ) ) + (array) get_option( 'zdz_business_profile' ) );
		ZDZ_Business_Profile::flush();
		$this->assertStringContainsString( 'your business', ZDZ_Password_Signin::weakness( 'Beekeeping 2026!', ZDZ_Password_Signin::known( null ) ) );
		$says = static function (): string { return self::call( 'ZDZ_Home_Start', 'words' )['aloneSays']; };
		$this->assertStringStartsWith( 'Seven apps', $says() );
		add_filter( 'zdz_home_start_apps', static function () { return array( 'estimate-creator', 'jobs', 'stock' ); } );
		$this->assertStringStartsWith( '3 apps', $says() );
	}

	/* ------------------------------------------------------------ by text, and what it learns by being used */

	/** One person, nobody else on the site's estimates. */
	private function alone(): int {
		$me = $this->person( 'Alex Reed', 'administrator' );
		wp_set_current_user( $me );
		ZDZ_Home_Start::choose( 'alone' );
		ZEST_Tax::flush();
		return $me;
	}

	private function setup_of( string $path, array $body ): array {
		$r = new WP_REST_Request( 'POST', '/' . ZDZ_REST_NS . '/setup' . $path );
		$r->set_header( 'Content-Type', 'application/json' );
		$r->set_body( (string) wp_json_encode( $body ) );
		$a = rest_do_request( $r );
		return array( $a->get_status(), $a->get_data() );
	}

	public function test_an_estimate_goes_by_text_and_only_their_word_marks_it_sent(): void {
		$me = $this->alone();
		$es = $this->estimate( $me, array( 'customer_email' => '', 'customer_phone' => '', 'status' => 'pending_push' ) );
		$go = function ( string $what, array $more = array() ) use ( $me, $es ) { return $this->ask( $me, $what, ZEST_NONCE, array( 'id' => $es ) + $more ); };
		$this->assertSame( 'no_number', $go( 'zest_text_preview', array( 'approved' => $go( 'zest_approve' )[0] ) )[1]['code'] );
		$this->assertTrue( $go( 'zest_sheet_email', array( 'email' => '701 555 0133' ) )[0], 'asked where it should go, a number is an answer' );
		$row = (array) ZEST_Access::row( $es );
		$this->assertSame( array( '', '701 555 0133' ), array( (string) $row['customer_email'], $row['customer_phone'] ) );
		$this->assertFalse( $go( 'zest_sheet_email', array( 'email' => 'not an address' ) )[0] );
		$go( 'zest_approve' );
		$look = $go( 'zest_text_preview' );
		$this->assertTrue( $look[0], (string) wp_json_encode( $look[1] ) );
		$this->assertSame( '701 555 0133', $look[1]['to'] );
		$this->assertStringStartsWith( 'Hi Morgan, here is your estimate', $look[1]['text'] );
		$this->assertStringContainsString( "2 x Shelf: $200.00\nTotal: $200.00\n", $look[1]['text'] );
		$this->assertNull( ZEST_Access::row( $es )['sent_at'], 'looking at it, and opening Messages, marks nothing' );
		$this->assertSame( 'moved', $go( 'zest_texted', array( 'to' => '701 555 0199' ) )[1]['code'] );
		$this->assertTrue( $go( 'zest_texted', array( 'to' => '(701) 555-0133' ) )[0] );
		$row = (array) ZEST_Access::row( $es );
		$this->assertSame( array( 'sent', true ), array( $row['status'], '' !== (string) $row['sent_at'] ) );

		$this->ask( $me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) );
		$bill = $go( 'zest_text_preview', array( 'invoice' => 1 ) );
		$this->assertStringContainsString( 'here is invoice #', $bill[1]['text'] );
		$this->assertTrue( $go( 'zest_texted', array( 'invoice' => 1, 'to' => $bill[1]['to'] ) )[0] );
		$facts = ZEST_Own_Invoice::facts( (int) ZEST_Access::row( $es )['converted_invoice_id'], (array) ZEST_Access::row( $es ) );
		$this->assertSame( array( '701 555 0133', '', true ), array( $facts['tel'], $facts['email'], '' !== $facts['sent_on'] ) );

		ZDZ_Home_Start::choose( 'team' );
		$this->assertFalse( $go( 'zest_text_preview' )[0], 'a team sends the way it did' );
	}

	public function test_a_copy_that_changed_is_not_texted_before_it_is_looked_at(): void {
		$me = $this->alone();
		$es = $this->estimate( $me, array( 'customer_email' => '', 'customer_phone' => '701 555 0133', 'status' => 'pending_push' ) );
		$this->ask( $me, 'zest_approve', ZEST_NONCE, array( 'id' => $es ) );
		$GLOBALS['wpdb']->update( ZEST_DB::estimates_table(), array( 'items_json' => '[{"description":"Shelf","unit_price":500,"quantity":2}]' ), array( 'id' => $es ) );
		$this->assertFalse( $this->ask( $me, 'zest_text_preview', ZEST_NONCE, array( 'id' => $es ) )[0] );
		$free = $this->estimate( $me, array( 'customer_phone' => '701 555 0133', 'items_json' => '[{"description":"Shelf","unit_price":0,"quantity":1}]' ) );
		$this->assertFalse( $this->ask( $me, 'zest_texted', ZEST_NONCE, array( 'id' => $free, 'to' => '701 555 0133' ) )[0] );
	}

	public function test_the_next_estimate_knows_the_customer_the_work_and_where_it_was(): void {
		$me = $this->alone();
		$es = $this->estimate( $me, array( 'customer_name' => 'Mike Alvarez', 'customer_email' => '', 'customer_phone' => '701 555 0133', 'billing_doc_num' => 'EST-1' ) );
		$this->estimate( $me, array( 'customer_name' => 'Gone Example', 'customer_phone' => '701 555 0177', 'status' => 'void' ) );
		$this->job( array( 'estimate_id' => $es, 'assigned_user_id' => $me, 'created_by' => $me, 'status' => 'open', 'component' => 'other', 'customer_name' => 'Mike Alvarez', 'customer_address' => '22 Oak Lane, Fargo, ND 58102', 'notes' => '', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		$who = function ( string $q ) use ( $me ) { return $this->ask( $me, 'zest_people', ZEST_NONCE, array( 'q' => $q ) )[1]['people']; };
		$this->assertSame( array( 'Mike Alvarez', '701 555 0133', '22 Oak Lane', 'Fargo', 'ND', '58102', 'EST-1', false ), array_map( static function ( $k ) use ( $who ) { return $who( 'mi' )[0][ $k ]; }, array( 'name', 'phone', 'street', 'city', 'state', 'zip', 'number', 'sure' ) ) );
		$this->assertTrue( $who( '7015550133' )[0]['sure'] );
		$this->assertSame( array(), $who( '7015550177' ), 'what was taken off the lists is not brought up' );
		$this->assertSame( 'ND', $this->ask( $me, 'zest_town', ZEST_NONCE, array( 'city' => 'fargo' ) )[1]['state'] );
		$this->assertSame( array( array( 'name' => 'Shelf', 'price' => 100 ) ), $this->ask( $me, 'zest_usual', ZEST_NONCE, array() )[1]['lines'] );
		$read = $this->ask( $me, 'zest_parse', ZEST_NONCE, array( 'text' => 'mow lawn 45, mike', 'key' => 'k1' ) );
		$this->assertSame( array( 'Mike Alvarez', 'Mow lawn', 45 ), array( $read[1]['estimate']['customer']['name'], $read[1]['estimate']['line_items'][0]['description'], $read[1]['estimate']['line_items'][0]['unit_price'] ) );

		$them = $this->person( 'Robin Hale', 'zdz_sales', 'RH' );
		$this->assertSame( array(), $this->ask( $them, 'zest_people', ZEST_NONCE, array( 'q' => 'mi' ) )[1]['people'] ?? array(), 'only among the estimates this person may open' );
		wp_set_current_user( $me );
		ZDZ_Home_Start::choose( 'team' );
		$this->assertSame( array( array(), array() ), array( $who( 'mi' ), $this->ask( $me, 'zest_usual', ZEST_NONCE, array() )[1]['lines'] ), 'a team has its own ways' );
	}

	public function test_a_tax_a_way_to_pay_and_a_new_price_are_taken_up_from_use(): void {
		$me = $this->alone();
		$this->assertSame( array( 400, 400 ), array( $this->setup_of( '/tax', array( 'name' => 'Sales tax', 'percent' => 0 ) )[0], $this->setup_of( '/tax', array( 'name' => '', 'percent' => 8 ) )[0] ) );
		$this->assertSame( 200, $this->setup_of( '/tax', array( 'name' => 'Sales tax', 'percent' => 8.25 ) )[0] );
		$this->assertSame( array( array( 'name' => 'Sales tax', 'percent' => 8.25, 'usual' => true ) ), ZDZ_Business_Profile_Paper::rates() );
		$this->assertSame( 409, $this->setup_of( '/tax', array( 'name' => 'Other', 'percent' => 5 ) )[0], 'a list that is there is not written over' );

		$this->setup_of( '/pay', array( 'ways' => array( 'Cash' ) ) );
		$es  = $this->estimate( $me );
		$this->ask( $me, 'zest_make_invoice', ZEST_NONCE, array( 'id' => $es ) );
		$inv = (int) ZEST_Access::row( $es )['converted_invoice_id'];
		$this->assertSame( 'Cash', ZEST_Own_Invoice::facts( $inv, (array) ZEST_Access::row( $es ) )['ways'][0]['label'], 'what stands on the papers goes first' );
		$this->assertSame( '', $this->ask( $me, 'zest_invoice_paid', ZEST_NONCE, array( 'id' => $es, 'amount' => 20, 'method' => 'cash' ) )[1]['way'] );
		$this->assertSame( 'Check', $this->ask( $me, 'zest_invoice_paid', ZEST_NONCE, array( 'id' => $es, 'amount' => 20, 'method' => 'check' ) )[1]['way'] );
		$this->assertSame( array( 'Cash', 'Check' ), $this->setup_of( '/pay/add', array( 'way' => 'Check' ) )[1]['pay'] );
		$this->assertSame( array( 'Cash', 'Check' ), $this->setup_of( '/pay/add', array( 'way' => 'check' ) )[1]['pay'], 'once' );
		$this->assertSame( array( '', 'check' ), array( $this->ask( $me, 'zest_invoice_paid', ZEST_NONCE, array( 'id' => $es, 'amount' => 20, 'method' => 'check' ) )[1]['way'], ZEST_Own_Invoice::facts( $inv, (array) ZEST_Access::row( $es ) )['ways'][0]['key'] ) );

		$this->setup_of( '/prices', array( 'list' => array( array( 'name' => 'TV mount', 'price' => 150 ) ) ) );
		$id = ZDZ_Setup::prices()[0]['id'];
		$this->setup_of( '/prices', array( 'list' => array( array( 'name' => 'TV mount', 'price' => 160 ) ) ) );
		$lines = static function ( string $typed ): array { return array_map( static function ( array $l ): array { return array( $l['description'], (float) $l['unit_price'] ); }, ( new ZEST_Estimate_Engine() )->parse( $typed, array( 'is_new_estimate' => true ) )['estimate']['line_items'] ); };
		$this->assertSame( array( array( 'Fix door', 200.0 ), array( 'TV mount', 150.0 ) ), $lines( 'fix door 200, TV mount' ) );
		$this->assertSame( array( array( 'Fix door', 200.0 ), array( 'TV mount', 0.0 ) ), $lines( 'fix door 200, TV mount included' ), 'what is included is not at the price of the list' );
		$this->assertSame( 150.0, ZDZ_Setup::prices()[0]['price'], 'for once' );
		$this->assertSame( 1, $this->setup_of( '/prices', array( 'list' => array(), 'usual' => array( array( 'id' => $id, 'price' => 160 ), array( 'id' => 'nothing', 'price' => 9 ), array( 'id' => $id, 'price' => 0 ) ) ) )[1]['kept'] );
		$this->assertSame( array( array( 'TV mount', 160.0 ) ), array_map( static function ( $p ) { return array( $p['name'], $p['price'] ); }, ZDZ_Setup::prices() ) );
		$them = $this->person( 'Robin Hale', 'zdz_sales', 'RH' );
		wp_set_current_user( $them );
		$this->assertSame( array( 403, 403 ), array( $this->setup_of( '/tax', array( 'name' => 'x', 'percent' => 1 ) )[0], $this->setup_of( '/pay/add', array( 'way' => 'x' ) )[0] ) );
	}

	public function test_the_next_job_starts_at_their_usual_hour(): void {
		$me  = $this->alone();
		$set = array( 'usual' => '09:00', 'step' => 15, 'usual_min' => 60 );
		$job = function ( string $from, string $to, string $status = 'open' ) use ( $me ) { $this->job( array( 'assigned_user_id' => $me, 'created_by' => $me, 'status' => $status, 'component' => 'other', 'customer_name' => 'X Example', 'notes' => '', 'scheduled_start_utc' => $from, 'scheduled_end_utc' => $to, 'scheduled_tz' => 'America/Chicago', 'created_at' => gmdate( 'Y-m-d H:i:s' ), 'updated_at' => gmdate( 'Y-m-d H:i:s' ) ) ); };
		$job( '2027-01-04 19:00:00', '2027-01-04 21:00:00' );
		$job( '2027-01-05 19:00:00', '2027-01-05 21:00:00', 'cancelled' );
		$this->assertSame( $set, ZJOB_Usual::learned( $set ), 'once is no habit, and a cancelled one is none' );
		$job( '2027-01-06 19:00:00', '2027-01-06 21:00:00' );
		$this->assertSame( array( 'usual' => '13:00', 'step' => 15, 'usual_min' => 120 ), ZJOB_Usual::learned( $set ) );
		ZDZ_Home_Start::choose( 'team' );
		$this->assertSame( $set, ZJOB_Usual::learned( $set ) );
	}
}
