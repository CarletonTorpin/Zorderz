<?php
/**
 * The plain parts of what somebody who works alone uses: a visit that is booked before there is an estimate (ZJOB_Book), the file
 * that takes their setup along (ZDZ_Setup_File), who a customer is (ZEST_Usual, ZEST_Customers), and the day that a note says
 * (ZNOTE_Alone). What needs a database is in tests/integration/OnePersonsDayTest.php.
 *
 * @package Zorderz\Tests
 */

use PHPUnit\Framework\TestCase;

$root = dirname( __DIR__, 2 );
require_once $root . '/zorderz/inc/class-zdz-business-profile.php';
require_once $root . '/zorderz/inc/class-zdz-home-start.php';
require_once $root . '/zorderz/inc/class-zdz-setup.php';
require_once $root . '/zorderz/inc/class-zdz-setup-file.php';
require_once $root . '/zorderz-apps/apps/jobs/includes/class-zjob-book.php';
foreach ( array( 'known-here', 'usual', 'customers' ) as $f ) {
	require_once $root . '/zorderz-apps/apps/estimate/includes/class-zest-' . $f . '.php';
}
foreach ( array( 'remind', 'alone' ) as $f ) {
	require_once $root . '/zorderz-apps/apps/notes/includes/class-znote-' . $f . '.php';
}

final class OnePersonTest extends TestCase {

	/* ---------------------------------------------------------------- a visit */

	public function test_a_time_is_one_that_is_on_the_calendar(): void {
		foreach ( array( '2027-01-05 10:00' => '2027-01-05 10:00', '2027-01-05T23:59' => '2027-01-05 23:59', '2028-02-29 00:00' => '2028-02-29 00:00' ) as $typed => $is ) {
			$this->assertSame( $is, ZJOB_Book::moment( $typed ) );
		}
		foreach ( array( '', '2027-02-30 10:00', '2027-02-29 10:00', '2027-01-05 24:00', '2027-01-05 10:60', '2027-01-05', '10:00', "2027-01-05 10:00\n", '2027-1-5 9:00', '2027-01-05 10:00:00' ) as $typed ) {
			$this->assertSame( '', ZJOB_Book::moment( $typed ), $typed );
		}
	}

	public function test_what_it_is_about_and_an_email_address_go_into_the_notes_and_come_out_again(): void {
		foreach ( array( array( 'Look at the back gate', 'riley@example.com' ), array( "Two things:\nthe gate\nthe lamp", '' ), array( '', 'riley@example.com' ), array( '', '' ) ) as list( $what, $email ) ) {
			$this->assertSame( array( 'what' => $what, 'email' => $email ), ZJOB_Book::parts( ZJOB_Book::notes( $what, $email ) ) );
		}
		$this->assertSame( array( 'what' => 'Fix the gate', 'email' => '' ), ZJOB_Book::parts( "\r\n Fix the gate \r\n\r\n" ), 'notes that somebody else wrote' );
	}

	public function test_work_is_told_from_a_reason_to_come_by(): void {
		foreach ( array( 'Fix the back gate', 'Hang a door', 'Gutters', 'Replace a lock', 'Seal the deck', 'Seed the lawn', 'Pricey oak floor', 'Freezer door', 'Comb the yard' ) as $s ) {
			$this->assertTrue( ZJOB_Book::is_work( $s ), $s );
		}
		foreach ( array( 'Look at the back gate', 'Looking at a door', 'take a look at the roof', 'See the yard', 'Measure for shelves', 'Measuring', 'Inspection of the roof', 'Estimate for a fence', 'Quote: two doors', 'Free estimate', 'Give a price', 'Visit', '', '  ' ) as $s ) {
			$this->assertFalse( ZJOB_Book::is_work( $s ), $s );
		}
	}

	/* ---------------------------------------------------------------- the file */

	private static function file( array $more = array() ): array {
		return array_replace_recursive( array(
			'zorderz_data_bundle' => array( 'format_version' => 1 ),
			'options'             => array(
				'zdz_business_profile'  => array(
					'identity'  => array( 'trading_name' => ' Oak Street Handyman ' ),
					'contact'   => array( 'phone' => '701-555-0100', 'address' => array( 'street' => '9 Oak St', 'locality' => 'Fargo' ) ),
					'documents' => array( 'payment_methods' => array( 'Cash', 'Check' ) ),
					'tax'       => array( 'rates' => array( array( 'name' => 'Sales tax', 'percent' => 7.5 ) ) ),
				),
				'zest_invoice_due_days' => '14',
				'zhr_by_job'            => '1',
			),
			'wp_settings'         => array( 'timezone_string' => 'America/Chicago' ),
			'tables'              => array(
				'zdz_pricing_schemes' => array( array( 'id' => 's1', 'method' => 'per_unit', 'params' => '{"rate":95}' ), array( 'id' => 's2', 'method' => 'flat', 'params' => array( 'amount' => '40.005' ) ), array( 'id' => 's3', 'method' => 'matrix', 'params' => '{}' ) ),
				'zdz_items'           => array( array( 'display_name' => 'Hang a door', 'pricing_scheme_id' => 's1', 'active' => 1 ), array( 'display_name' => 'Trip', 'pricing_scheme_id' => 's2' ), array( 'display_name' => 'By size', 'pricing_scheme_id' => 's3' ), array( 'display_name' => 'Old', 'pricing_scheme_id' => 's1', 'active' => '0' ) ),
			),
			'mine'                => array( 'first_name' => 'Jo', 'logo' => 'data:image/png;base64,iVBORw0KGgo=' ),
		), $more );
	}

	public function test_a_file_is_read_part_by_part(): void {
		$is = ZDZ_Setup_File::understand( self::file() );
		$this->assertSame( array( 'name' => 'Oak Street Handyman', 'phone' => '701-555-0100', 'street' => '9 Oak St', 'locality' => 'Fargo' ), $is['fields'] );
		$this->assertSame( array( array( 'Cash', 'Check' ), 14, '1', 'America/Chicago', 'Jo' ), array( $is['ways'], $is['due'], $is['hours'], $is['zone'], $is['first'] ) );
		$this->assertSame( array( array( 'name' => 'Hang a door', 'price' => 95.0 ), array( 'name' => 'Trip', 'price' => 40.01 ) ), $is['prices'], 'only what has a price of its own, and is still on the list' );
		$this->assertSame( 'data:image/png;base64,iVBORw0KGgo=', $is['logo'] );
		$this->assertCount( 1, $is['tax'] );
	}

	public function test_what_is_no_setup_file_or_carries_accounts_is_none(): void {
		foreach ( array( null, '', 'text', 7, array(), array( 'zorderz_data_bundle' => 'yes' ), self::file( array( 'users' => array( array( 'user_login' => 'x' ) ) ) ) ) as $b ) {
			$this->assertNull( ZDZ_Setup_File::understand( $b ) );
		}
	}

	public function test_a_broken_part_costs_only_itself(): void {
		$is = ZDZ_Setup_File::understand( self::file( array(
			'options'     => array( 'zdz_business_profile' => array( 'contact' => array( 'phone' => array( 'no' ) ), 'documents' => array( 'payment_methods' => array( array( 'x' ), str_repeat( 'a', 90 ) ) ), 'tax' => array( 'rates' => array( 'seven' ) ) ), 'zest_invoice_due_days' => '9000', 'zhr_by_job' => 'maybe' ),
			'wp_settings' => array( 'timezone_string' => array() ),
			'mine'        => array( 'first_name' => array(), 'logo' => 'data:image/svg+xml;base64,PHN2Zz4=' ),
			'tables'      => array( 'zdz_pricing_schemes' => array( array( 'id' => 's1', 'method' => 'per_unit', 'params' => '{"rate":-5}' ), 'broken' ), 'zdz_items' => array( 'broken' ) ),
		) ) );
		$this->assertSame( 'Oak Street Handyman', $is['fields']['name'] );
		$this->assertArrayNotHasKey( 'phone', $is['fields'] );
		$this->assertSame( array( str_repeat( 'a', 40 ) ), $is['ways'] );
		$this->assertSame( array( array(), null, '', '', '', '' ), array( $is['tax'], $is['due'], $is['hours'], $is['zone'], $is['first'], $is['logo'] ) );
		$this->assertSame( array(), $is['prices'] );
		$big = self::file();
		$big['mine']['logo'] = 'data:image/png;base64,' . str_repeat( 'A', (int) ( ZDZ_Setup_File::LOGO * 1.5 ) );
		$this->assertSame( '', ZDZ_Setup_File::understand( $big )['logo'], 'a picture that is too large' );
	}

	public function test_the_file_is_named_after_the_business_in_letters_every_computer_keeps(): void {
		foreach ( array(
			'Oak Street Handyman'      => 'Oak Street Handyman - Zorderz setup.json',
			'Riley & Sons / "Repairs"' => 'Riley Sons Repairs - Zorderz setup.json',
			'Müller Haus'              => 'Müller Haus - Zorderz setup.json',
			'../../etc'                => 'etc - Zorderz setup.json',
			'...'                      => 'Zorderz setup.json',
			''                         => 'Zorderz setup.json',
		) as $name => $file ) {
			$this->assertSame( $file, ZDZ_Setup_File::file_name( $name ) );
		}
		$this->assertLessThan( 90, mb_strlen( ZDZ_Setup_File::file_name( str_repeat( 'Long name ', 40 ) ) ) );
	}

	/* ---------------------------------------------------------------- the customers */

	private static function row( string $name, array $more = array() ): array {
		return $more + array( 'billing_doc_num' => '', 'customer_name' => $name, 'customer_email' => '', 'customer_phone' => '', 'customer_street' => '', 'customer_city' => '', 'customer_state' => '', 'customer_zip' => '' );
	}

	public function test_each_customer_knows_which_papers_and_visits_are_theirs(): void {
		$rows = array(
			self::row( 'Riley Reed', array( 'customer_phone' => '(701) 555-0133' ) ),
			self::row( 'Sam' ),
			self::row( 'Riley Reed', array( 'customer_street' => '14 Elm St', 'customer_city' => 'Fargo' ) ),
			self::row( '' ),
			self::row( 'Sam' ),
			self::row( 'R. Reed', array( 'customer_phone' => '+1 701 555 0133' ) ),
		);
		$of  = null;
		$all = ZEST_Usual::people( $rows, $of );
		$this->assertSame( array( 'Riley Reed', 'Sam', 'Sam', 'R. Reed' ), array_column( $all, 'name' ), 'a first name alone is nobody in particular, and another name at a number is somebody else' );
		$this->assertSame( array( array( 0, 2 ), array( 1 ), array( 4 ), array( 5 ) ), $of );
		$this->assertSame( array( '(701) 555-0133', '14 Elm St' ), array( $all[0]['phone'], $all[0]['street'] ) );
	}

	public function test_a_whole_name_that_one_customer_has_is_sure(): void {
		$all  = ZEST_Usual::people( array( self::row( 'Riley Reed', array( 'customer_phone' => '701-555-0133' ) ), self::row( 'Sam' ), self::row( 'Pat Example', array( 'customer_phone' => '701-555-0101' ) ), self::row( 'Pat Example', array( 'customer_phone' => '701-555-0102' ) ) ) );
		$sure = static function ( string $q ) use ( $all ): array { return array_column( ZEST_Usual::like( $all, $q ), 'sure' ); };
		$this->assertSame( array( true ), $sure( 'riley  reed' ) );
		$this->assertSame( array( false ), $sure( 'Riley' ), 'a part of a name is only a hint' );
		$this->assertSame( array( false ), $sure( 'Sam' ), 'a first name is no whole name' );
		$this->assertSame( array( false, false ), $sure( 'Pat Example' ), 'two of them: nobody is sure' );
		$this->assertSame( array( true ), $sure( '701 555 0102' ) );
	}

	public function test_a_customer_is_named_by_any_paper_or_visit_of_theirs(): void {
		$all = array( array( 'name' => 'Riley Reed', 'estimates' => array( 12, 4 ), 'visits' => array( array( 'job' => '7' ) ) ), array( 'name' => 'Sam', 'estimates' => array(), 'visits' => array( array( 'job' => 12 ) ) ) );
		$who = static function ( string $k ) use ( $all ): string { return (string) ( ZEST_Customers::named( $all, $k )['name'] ?? '' ); };
		$this->assertSame( array( 'Riley Reed', 'Riley Reed', 'Riley Reed', 'Sam', '', '', '', '', '' ), array_map( $who, array( 'e12', 'e4', 'j7', 'j12', 'e7', 'x12', '12', "e12\n", 'e' . str_repeat( '9', 30 ) ) ) );
	}

	/* ---------------------------------------------------------------- a note */

	public function test_a_day_that_is_still_to_come_is_heard_in_the_words(): void {
		$fri = '2027-01-01';
		foreach ( array(
			'Call Pat tomorrow'                 => '2027-01-02',
			'call Pat on Tuesday'               => '2027-01-05',
			'Order the hinges on January 8'     => '2027-01-08',
			'Need to bring the ladder Monday'   => '2027-01-04',
			'Pat needs the key tomorrow'        => '2027-01-02',
		) as $body => $day ) {
			$this->assertSame( $day, ZNOTE_Alone::day_in( $body, $fri, 12, 'mdy' ), $body );
		}
	}

	public function test_what_is_done_already_and_what_names_no_day_is_no_reminder(): void {
		foreach ( array( 'Fixed the gate on Friday', 'I called Pat on Tuesday', 'Pat paid on Monday', 'She was here on Tuesday', 'The gate code is 4411', 'Lock is a 2 inch one', '' ) as $body ) {
			$this->assertSame( '', ZNOTE_Alone::day_in( $body, '2027-01-01', 12, 'mdy' ), $body );
		}
	}

	public function test_on_its_day_a_note_reads_as_it_is_that_day(): void {
		$this->assertSame( 'Call Pat today', ZNOTE_Alone::line( 'Call Pat tomorrow', 'today' ) );
		$this->assertSame( 'Today: call Pat', ZNOTE_Alone::line( 'Tomorrow: call Pat', 'today' ) );
		$this->assertSame( 'From yesterday: Call Pat', ZNOTE_Alone::line( 'Call Pat tomorrow', 'yesterday' ) );
		$this->assertSame( 'Two lines in one', ZNOTE_Alone::line( "Two lines\n  in one ", 'today' ) );
		$long = ZNOTE_Alone::line( str_repeat( 'Bring the long ladder, ', 9 ), 'today' );
		$this->assertLessThanOrEqual( ZNOTE_Alone::LONGEST + 1, mb_strlen( $long ) );
		$this->assertMatchesRegularExpression( '/ (?:Bring|the|long|ladder)…\z/u', $long, 'cut behind a word' );
		$this->assertSame( str_repeat( 'a', 86 ) . '…', ZNOTE_Alone::short( str_repeat( 'a', 86 ) . ', and some more of it' ), 'and without the comma' );
	}
}
