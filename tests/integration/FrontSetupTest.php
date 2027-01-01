<?php
/**
 * What a business tells Zorderz about itself on the front (ZDZ_Setup), with real tables: "Just me" takes the clock of the
 * device, each screen saves its own part and nothing else, prices typed on an estimate are found by the next one, and
 * nobody but whoever may set the business up reads or writes any of it.
 *
 * @package Zorderz\Tests
 */

final class FrontSetupTest extends ZDZ_Database_Case {

	private $owner;

	public function set_up() {
		parent::set_up();
		foreach ( array( ZDZ_Business_Profile::OPTION, 'timezone_string', ZDZ_Home_Start::CHOICE, ZDZ_Home_Start::APPS, ZDZ_Home_Start::DAY, ZDZ_Home_Start::SOLO ) as $o ) {
			delete_option( $o );
		}
		update_option( 'gmt_offset', 0 );
		ZDZ_Business_Profile::flush();
		ZDZ_Item_Engine::flush();
		foreach ( ZDZ_Item_Engine::all() as $i ) {
			ZDZ_Item_Engine::delete_item( $i['id'] );
		}
		$this->owner = $this->person( 'Alex Reed', 'administrator' );
		wp_set_current_user( $this->owner );
	}

	private function ask( string $path, ?array $body = null, string $base = '/setup' ): WP_REST_Response {
		$r = new WP_REST_Request( null === $body ? 'GET' : 'POST', '/' . ZDZ_REST_NS . $base . $path );
		if ( null !== $body ) {
			$r->set_header( 'Content-Type', 'application/json' );
			$r->set_body( (string) wp_json_encode( $body ) );
		}
		return rest_do_request( $r );
	}

	private static function done( WP_REST_Response $r ): array {
		return array_keys( array_filter( array_column( $r->get_data()['steps'], 'done', 'key' ) ) );
	}

	private static function prices(): array {
		return array_column( ZDZ_Setup::prices(), 'price', 'name' );
	}

	/** name => array( quantity, price of one ) of what is read from these words, without Ai. */
	private function read( string $words ): array {
		$out = ( new ZEST_Estimate_Engine() )->parse( $words, array( 'user_id' => $this->owner ) );
		$got = array();
		foreach ( $out['estimate']['line_items'] ?? array() as $li ) {
			$got[ $li['description'] ] = array( (float) $li['quantity'], (float) $li['unit_price'] );
		}
		return $got;
	}

	public function test_a_team_starts_with_the_day_and_the_devices_clock(): void {
		$this->assertSame( 'America/Chicago', $this->ask( '', array( 'who' => 'team', 'zone' => 'America/Chicago' ), '/home/choice' )->get_data()['zone'] );
		$this->assertSame( array( true, false, null ), array( ZDZ_Home_Start::day_on(), ZDZ_Home_Start::alone(), ZDZ_Home_Start::apps() ), 'every app, and a first step above them' );
		$this->ask( '', array( 'who' => 'team', 'zone' => 'Europe/Lisbon' ), '/home/choice' );
		$this->assertSame( 'America/Chicago', get_option( 'timezone_string' ), 'one that is set stays' );
	}

	public function test_just_me_takes_the_devices_clock_while_there_is_none(): void {
		$this->assertSame( '', $this->ask( '', array( 'who' => 'alone', 'zone' => 'Etc/UTC' ), '/home/choice' )->get_data()['zone'], 'a device on world time knows no better' );
		$this->assertSame( '', $this->ask( '', array( 'who' => 'alone', 'zone' => 'Nowhere/Land' ), '/home/choice' )->get_data()['zone'] );
		$this->assertTrue( ZDZ_Site_Clock::unset_yet() );
		$this->assertFalse( ZDZ_Site_Clock::page_needs( $this->owner ), 'a chosen home has no card for it' );
		$this->assertSame( 'America/Chicago', $this->ask( '', array( 'who' => 'alone', 'zone' => 'America/Chicago' ), '/home/choice' )->get_data()['zone'] );
		$this->assertSame( 'America/Chicago', get_option( 'timezone_string' ) );
		$this->ask( '', array( 'who' => 'alone', 'zone' => 'Europe/Lisbon' ), '/home/choice' );
		$this->assertSame( 'America/Chicago', get_option( 'timezone_string' ), 'one that is set stays' );
		$this->assertSame( 200, $this->ask( '/clock', array( 'zone' => 'America/Denver' ) )->get_status() );
		$this->assertSame( 'America/Denver', wp_timezone_string(), 'until somebody chooses another from the list' );
		$this->assertSame( 400, $this->ask( '/clock', array( 'zone' => 'Nowhere/Land' ) )->get_status() );
	}

	public function test_the_country_comes_with_the_clock_when_nobody_named_one(): void {
		$at = function ( string $zone, array $profile = array() ): array {
			update_option( 'timezone_string', '' );
			update_option( ZDZ_Business_Profile::OPTION, $profile );
			ZDZ_Business_Profile::flush();
			$this->ask( '', array( 'who' => 'alone', 'zone' => $zone ), '/home/choice' );
			ZDZ_Business_Profile::flush();
			return array( ZDZ_Business_Profile::country(), ZDZ_Business_Profile::get( 'locale.currency' ), ZDZ_Business_Profile::known_country( (string) ( get_option( ZDZ_Business_Profile::OPTION )['contact']['address']['country'] ?? '' ) ) );
		};
		$this->assertSame( array( 'US', 'USD', '' ), $at( 'America/Chicago' ), 'nothing to add' );
		$this->assertSame( array( 'GB', 'GBP', 'GB' ), $at( 'Europe/London' ) );
		$this->assertSame( 150.0, ZDZ_Setup::amount( '£150' ) );
		$this->assertSame( '', ZDZ_Business_Profile::address_line(), 'nobody typed an address' );
		$this->assertSame( 'INR', $at( 'Asia/Calcutta' )[1], 'the old name, as browsers say it' );
		$this->assertSame( 'Asia/Kolkata', get_option( 'timezone_string' ), 'kept by today\'s name: many servers know no other' );
		$at( 'America/Indianapolis' );
		$this->assertSame( 'America/Indiana/Indianapolis', get_option( 'timezone_string' ) );
		$this->assertSame( array( 'CA', 'CAD', 'CA' ), $at( 'Europe/London', array( 'contact' => array( 'address' => array( 'country' => 'Canada' ) ) ) ), 'what the business said counts' );
		$this->assertSame( 'EUR', $at( 'Europe/London', array( 'locale' => array( 'currency' => 'EUR' ) ) )[1] );
		update_option( ZDZ_Business_Profile::OPTION, array() );
		update_option( 'timezone_string', 'Australia/Sydney' );   // set in WordPress before the app was opened
		ZDZ_Business_Profile::flush();
		$this->ask( '', array( 'who' => 'alone', 'zone' => 'Australia/Sydney' ), '/home/choice' );
		ZDZ_Business_Profile::flush();
		$this->assertSame( 'AUD', ZDZ_Business_Profile::get( 'locale.currency' ) );
		update_option( ZDZ_Business_Profile::OPTION, array() );
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', '2' );
		ZDZ_Business_Profile::flush();
		$this->assertSame( 200, $this->ask( '', array( 'who' => 'alone', 'zone' => 'Europe/London' ), '/home/choice' )->get_status(), 'an offset is no place' );
	}

	/** How customers pay is asked before the first invoice where a site began with the question on home; one at work is left alone. */
	public function test_only_a_site_that_began_with_the_question_is_asked_how_customers_pay(): void {
		wp_set_current_user( $this->owner );
		$this->assertTrue( ZDZ_Setup::for_js( $this->owner )['pays'] );
		ZDZ_Home_Start::choose( 'team' );
		$this->assertFalse( ZDZ_Setup::for_js( $this->owner )['pays'] );
		$this->ask( '/pay', array( 'ways' => array( 'Check' ) ) );
		$this->assertTrue( ZDZ_Setup::for_js( $this->owner )['pays'] );
	}

	public function test_ways_to_pay_that_the_paper_names_already_are_there(): void {
		update_option( ZEST_Doc_Renderer::PAY_NAMES_OPT, array( 'Check', 'Venmo' ) );
		$r = $this->ask( '' );
		$this->assertSame( array( array( 'Check', 'Venmo' ), true ), array( $r->get_data()['pay'], in_array( 'pay', self::done( $r ), true ) ) );
	}

	public function test_each_screen_saves_its_own_part_and_the_customer_reads_it(): void {
		$this->assertSame( array(), self::done( $this->ask( '' ) ) );
		foreach ( array( array( 'name' => '', 'phone' => '555-0142' ), array( 'name' => '  ' ), array( 'phone' => '555-0142' ), array( 'name' => array( 'x' ) ) ) as $none ) {
			$no = $this->ask( '/business', $none );
			$this->assertSame( array( 400, 'name' ), array( $no->get_status(), $no->get_data()['data']['field'] ), 'without a name the customer would read the site\'s' );
		}
		$no = $this->ask( '/business', array( 'name' => 'Oak Street Handyman', 'email' => 'not an address' ) );
		$this->assertSame( array( 400, 'email', false ), array( $no->get_status(), $no->get_data()['data']['field'], ZDZ_Setup::named() ), 'all of a screen or none of it' );
		$ok = $this->ask( '/business', array( 'name' => 'Oak Street <b>Handyman</b>', 'phone' => '555-0142' ) );
		$this->assertSame( array( 200, true, 'OSH', array( 'business' ) ), array( $ok->get_status(), $ok->get_data()['named'], $ok->get_data()['initials'], self::done( $ok ) ) );
		$this->assertSame( 'Oak Street Handyman', ZDZ_Business_Profile::name() );
		$this->assertSame( 400, $this->ask( '/address', array( 'street' => '1 Oak St', 'country' => 'Narnia' ) )->get_status() );
		$this->ask( '/address', array( 'street' => '1 Oak St', 'locality' => 'Springfield', 'region' => 'IL', 'postal' => '62701', 'country' => '' ) );
		$this->assertStringContainsString( 'Springfield', ZDZ_Business_Profile::address_line() );
		$pay = $this->ask( '/pay', array( 'ways' => array( 'Check', ' check ', 'Zelle', '', array( 'x' ), '<i>Card</i>' ) ) );
		$this->assertSame( array( 'check', 'Zelle', 'Card' ), $pay->get_data()['pay'] );
		$this->assertSame( array( 'business', 'address', 'pay' ), self::done( $pay ) );
		$this->assertSame( array( 30, false ), array( $pay->get_data()['due'], get_option( ZEST_Doc_Renderer::DUE_DAYS_OPT ) ), 'nothing said about when: the usual 30 days, and no setting' );
		$this->ask( '/pay', array( 'ways' => array( 'Check' ), 'due' => 30 ) );
		$this->assertFalse( get_option( ZEST_Doc_Renderer::DUE_DAYS_OPT ), 'what it is already is no choice' );
		foreach ( array( array( 0, 0 ), array( 14, 14 ), array( -1, 14 ), array( 900, 14 ), array( 'soon', 14 ), array( array( 7 ), 14 ) ) as $due ) {
			$this->assertSame( array( 200, $due[1] ), array( $this->ask( '/pay', array( 'ways' => array( 'Check' ), 'due' => $due[0] ) )->get_status(), ZEST_Doc_Renderer::due_days() ), (string) wp_json_encode( $due[0] ) );
		}
		$this->assertSame( '555-0142', ZDZ_Business_Profile::get( 'contact.phone' ), 'one screen leaves what another one saved' );
	}

	public function test_the_name_the_site_has_already_is_offered(): void {
		update_option( 'blogname', 'Maple Lane Repairs' );
		$this->assertSame( 'Maple Lane Repairs', $this->ask( '' )->get_data()['business']['name'] );
		update_option( 'blogname', 'My WordPress Website' );
		$this->assertSame( '', $this->ask( '' )->get_data()['business']['name'], 'nobody calls a business that' );
	}

	public function test_a_picture_from_the_phone_is_the_logo_and_anything_else_is_not(): void {
		$send = function ( string $bytes, string $name ): WP_REST_Response {
			$tmp = wp_tempnam( $name );
			file_put_contents( $tmp, $bytes );
			$r = new WP_REST_Request( 'POST', '/' . ZDZ_REST_NS . '/setup/logo' );
			$r->set_file_params( array( 'logo' => array( 'name' => $name, 'type' => 'image/png', 'tmp_name' => $tmp, 'error' => 0, 'size' => strlen( $bytes ) ) ) );
			return rest_do_request( $r );
		};
		$this->assertSame( 400, $send( '<?php echo 1;', 'logo.png' )->get_status() );
		$this->assertSame( 400, $send( '<svg xmlns="http://www.w3.org/2000/svg"></svg>', 'logo.svg' )->get_status() );
		if ( function_exists( 'imagewebp' ) ) {
			$i = imagecreatetruecolor( 30, 10 );
			ob_start();
			imagewebp( $i );
			$this->assertSame( 400, $send( (string) ob_get_clean(), 'logo.webp' )->get_status(), 'the PDF cannot hold one: the page makes a PNG of it first' );
		}
		$this->assertFalse( in_array( 'logo', self::done( $this->ask( '' ) ), true ) );
		$png = static function ( int $w, int $h ): string { $i = imagecreatetruecolor( $w, $h ); ob_start(); imagepng( $i ); return (string) ob_get_clean(); };
		$ok  = $send( $png( 300, 100 ), 'My Logo Final.png' );
		$this->assertSame( 200, $ok->get_status() );
		$url = $ok->get_data()['logo'];
		$this->assertMatchesRegularExpression( '#/logo-[0-9a-f]{32}\.png$#', $url, 'no name anybody guesses' );
		$this->assertSame( array( $url, 'wide' ), array( ZDZ_Business_Profile::logo( 'wide', 'light' )['url'], ZDZ_Business_Profile::logo( 'wide', 'light' )['shape'] ) );
		$this->assertSame( 'private', get_post_status( attachment_url_to_postid( $url ) ) );
		ZDZ_Business_Profile::set( array( 'brand' => array( 'logo' => array( 'wide' => array( 'dark' => set_url_scheme( $url, 'https' ) ) ) ) ), 'setup' );   // as a site with https keeps it
		$file = ZEST_Desk::logo_file();
		$this->assertStringEndsWith( basename( $url ), $file );
		$this->assertSame( array( 300, 100 ), array_values( array_intersect_key( (array) self::call( 'ZEST_Desk_PDF', 'picture', $file ), array( 'w' => 1, 'h' => 1 ) ) ), 'and it is on the PDF' );
		$next = $send( $png( 200, 200 ), 'mark.png' )->get_data()['logo'];
		$this->assertSame( array( $next, $next ), array( ZDZ_Business_Profile::logo( 'wide', 'light' )['url'], ZDZ_Business_Profile::logo( 'square', 'dark' )['url'] ), 'another one takes its place, whatever its shape' );
		ZDZ_Business_Profile::set( array( 'brand' => array( 'logo' => array( 'wide' => array( 'dark' => 'https://example.com/lockup.png' ), 'square' => array( 'dark' => 'https://example.com/mark.png' ) ) ) ), 'admin' );
		$last = $send( $png( 200, 200 ), 'mark.png' )->get_data()['logo'];
		$this->assertSame( array( $last, 'https://example.com/mark.png' ), array( ZDZ_Business_Profile::logo( 'wide', 'light' )['url'], ZDZ_Business_Profile::logo( 'square', 'light' )['url'] ), 'the paper has the new one, and the mark from the Business Profile stays' );
		ZDZ_Business_Profile::set( array( 'brand' => array( 'logo' => array( 'wide' => array( 'dark' => '', 'light' => 'https://example.com/pale.png' ), 'square' => array( 'dark' => '' ) ) ) ), 'admin' );
		$last = $send( $png( 200, 200 ), 'mark.png' )->get_data()['logo'];
		$this->assertSame( $last, ZDZ_Business_Profile::logo( 'wide', 'light' )['url'], 'not the pale one, on white paper' );
		foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'numberposts' => -1 ) ) as $a ) {
			wp_delete_attachment( $a->ID, true );
		}
	}

	public function test_a_price_typed_once_is_found_by_the_next_estimate(): void {
		$this->assertSame( array( 'TV mount' => array( 1.0, 150.0 ), 'Shelves' => array( 2.0, 45.0 ) ), $this->read( 'TV mount $150, 2 shelves $45' ) );
		$this->assertSame( 2, $this->ask( '/prices', array( 'list' => array( array( 'name' => 'TV mount', 'price' => 150 ), array( 'name' => 'Shelves', 'price' => 45 ), array( 'name' => '', 'price' => 5 ), array( 'name' => 'Free look', 'price' => 0 ), 'x' ) ) )->get_data()['kept'] );
		$this->assertSame( array( 'Shelves' => 45.0, 'TV mount' => 150.0 ), self::prices() );
		$this->assertSame( array( 'TV mount' => array( 3.0, 150.0 ), 'Shelves' => array( 1.0, 45.0 ) ), $this->read( '3 TV mounts, 1 shelf' ) );
		$got = $this->read( 'TV mount, fix the TV mount bracket $20' );
		$this->assertSame( array( 150.0, 20.0 ), array_column( array_values( $got ), 1 ), 'what says more than the name, with a price of its own, is a line of its own' );
		$this->assertCount( 2, $got );
		$this->assertSame( 0, $this->ask( '/prices', array( 'list' => array( array( 'name' => 'tv mounts', 'price' => 99 ) ) ) )->get_data()['kept'], 'the list keeps its price: an estimate may cost less once' );
		$this->assertSame( 150.0, self::prices()['TV mount'] );
	}

	public function test_a_price_is_changed_and_taken_out_and_no_other_moves(): void {
		$this->ask( '/price', array( 'name' => 'Door', 'price' => '$80' ) );
		$this->ask( '/price', array( 'name' => 'Doorbell', 'price' => '35' ) );
		$this->assertSame( array( 'Doorbell' => array( 1.0, 35.0 ) ), $this->read( 'doorbell' ), 'a whole word, not a part of one' );
		$door = array_column( ZDZ_Setup::prices(), 'id', 'name' )['Door'];
		$this->assertSame( 200, $this->ask( '/price', array( 'id' => $door, 'name' => 'Inside door', 'price' => '1,090.50' ) )->get_status() );
		$this->assertSame( array( 'Doorbell' => 35.0, 'Inside door' => 1090.5 ), self::prices() );
		$this->assertSame( 400, $this->ask( '/price', array( 'name' => 'Gate', 'price' => 'a lot' ) )->get_status() );
		$this->assertSame( 400, $this->ask( '/price', array( 'name' => '', 'price' => '5' ) )->get_status() );
		$this->assertSame( 404, $this->ask( '/price', array( 'id' => 'gone', 'name' => 'Gate', 'price' => '5' ) )->get_status() );
		$this->ask( '/price/remove', array( 'id' => $door ) );
		$this->assertSame( array( 'Doorbell' => 35.0 ), self::prices() );
		$this->assertNull( ZDZ_Item_Engine::pricing_scheme( 'price-' . $door ), 'its price goes with it' );
	}

	/** A line may have a price that nobody typed: from the list, by a part of its name, or from an Ai. Only a person's own is offered. */
	public function test_only_a_price_somebody_typed_can_be_remembered(): void {
		$own = function ( string $words ): array {
			return array_column( ( new ZEST_Estimate_Engine() )->parse( $words, array( 'user_id' => $this->owner ) )['estimate']['line_items'], 'own_price', 'description' );
		};
		$this->assertSame( array( 'TV mount' => true ), $own( 'TV mount $150' ) );
		$this->ask( '/price', array( 'name' => 'Door', 'price' => '300' ) );
		$this->assertSame( array( 'Paint the fence' => true ), $own( 'door, paint the fence $90' ) );
		$this->assertSame( array(), $own( 'door $250' ), 'a price of the day for something in the list' );
		ZDZ_Item_Engine::save_scheme( array( 'id' => 'gate-300', 'name' => 'Gate', 'method' => 'per_unit', 'params' => array( 'rate' => 300, 'unit' => 'each' ) ) );
		ZDZ_Item_Engine::save_item( array( 'id' => 'gate', 'type' => 'product', 'display_name' => 'Gate', 'pricing_scheme_id' => 'gate-300' ) );
		$this->assertSame( 1, ZDZ_Setup::keep( array( array( 'name' => 'Front gate', 'price' => 250 ), array( 'name' => 'Door trim repair', 'price' => 80 ) ) ), 'the Item Engine has a price for a front gate, so 250 was for once' );
		$this->assertSame( array( 'Door' => 300.0, 'Door trim repair' => 80.0, 'Gate' => 300.0 ), self::prices() );
		$this->assertSame( 200, $this->ask( '/price', array( 'id' => 'gate', 'name' => 'Gate', 'price' => '310' ) )->get_status() );
		$this->assertSame( array( 'rate' => 310, 'unit' => 'each' ), array_map( static function ( $v ) { return is_float( $v ) ? (int) $v : $v; }, ZDZ_Item_Engine::pricing_scheme( 'gate-300' )['params'] ) );
	}

	public function test_a_new_name_lets_go_of_the_old_one(): void {
		$this->ask( '/price', array( 'name' => 'Shelf', 'price' => '45' ) );
		$id = array_column( ZDZ_Setup::prices(), 'id', 'name' )['Shelf'];
		$this->ask( '/price', array( 'id' => $id, 'name' => 'Cabinet', 'price' => '300' ) );
		$this->ask( '/price', array( 'name' => 'Shelf', 'price' => '50' ) );
		$this->assertSame( array( 'Shelf' => array( 2.0, 50.0 ), 'Cabinet' => array( 3.0, 300.0 ) ), $this->read( '2 shelves, 3 cabinets' ) );
		$no = $this->ask( '/price', array( 'id' => $id, 'name' => 'shelves', 'price' => '1' ) );
		$this->assertSame( array( 409, 'what' ), array( $no->get_status(), $no->get_data()['data']['field'] ), 'two of one name: nobody knows which counts' );
	}

	/** Whole words, whatever they are written in. */
	public function test_a_word_is_whole_in_every_script(): void {
		$this->ask( '/price', array( 'name' => 'Кран', 'price' => '70' ) );
		$this->assertSame( array( 'Кран' => array( 1.0, 70.0 ) ), $this->read( 'кран' ) );
		$this->assertSame( array(), $this->read( 'крановщик' ) );
		$this->ask( '/price', array( 'name' => 'नल', 'price' => '70' ) );
		$this->assertSame( array(), $this->read( 'नली' ) );
	}

	public function test_a_catalog_that_was_there_keeps_its_kinds_and_what_was_switched_off(): void {
		$kind = static function (): array {
			foreach ( ZDZ_Item_Engine::subtypes() as $k ) {
				if ( 'test-openings' === $k['slug'] ) {
					return array( $k['label'], $k['match_priority'], $k['scope'], $k['type'] );
				}
			}
			return array();
		};
		ZDZ_Item_Engine::save_scheme( array( 'id' => 'both', 'name' => 'Both', 'method' => 'per_unit', 'scope' => 'item', 'params' => array( 'rate' => 10 ) ) );
		ZDZ_Item_Engine::save_item( array( 'id' => 'gate', 'type' => 'service', 'subtype' => 'test-openings', 'subtype_label' => 'Doors & windows', 'match_priority' => 50, 'display_name' => 'Gate', 'aliases' => array( 'gates' ), 'pricing_scheme_id' => 'both' ) );
		ZDZ_Item_Engine::save_item( array( 'id' => 'old-gate', 'active' => false, 'display_name' => 'Old gate', 'pricing_scheme_id' => 'both' ) );
		ZDZ_Item_Engine::ensure_subtype( 'test-openings', 'Doors & windows', 'global', 'product', 80 );
		$was = $kind();
		$this->ask( '/price', array( 'id' => 'gate', 'name' => 'Garden gate', 'price' => '12' ) );
		$this->assertSame( $was, $kind() );
		$this->assertSame( array( 'Garden gate' => array( 2.0, 12.0 ) ), $this->read( '2 gates' ), 'a word somebody chose there goes on finding it' );
		$this->assertSame( 10, (int) ZDZ_Item_Engine::pricing_scheme( 'both' )['params']['rate'], 'one that is switched off keeps its price' );
		$this->ask( '/price/remove', array( 'id' => 'gate' ) );
		$this->assertNotContains( 'prices', self::done( $this->ask( '' ) ), 'nothing is in the list' );
		$this->assertSame( array( array(), false, 'Garden gate' ), array( self::prices(), ZDZ_Item_Engine::get( 'gate' )['active'], ZDZ_Item_Engine::get( 'gate' )['display_name'] ), 'made in the Item Engine: switched off, not deleted' );
		$this->assertSame( $was, $kind() );
	}

	/** A price with a least or a most is not one number: the list would say 20 and the estimate 25. */
	public function test_a_price_with_a_least_is_not_changed_here(): void {
		ZDZ_Item_Engine::save_scheme( array( 'id' => 'least', 'name' => 'Least', 'method' => 'per_unit', 'params' => array( 'rate' => 30, 'min' => 25 ) ) );
		ZDZ_Item_Engine::save_item( array( 'id' => 'trip', 'type' => 'service', 'display_name' => 'Trip', 'pricing_scheme_id' => 'least' ) );
		$this->assertSame( 409, $this->ask( '/price', array( 'id' => 'trip', 'name' => 'Trip', 'price' => '20' ) )->get_status() );
		$this->assertSame( array( null, false ), array( self::prices()['Trip'], ZDZ_Setup::prices()[0]['plain'] ), 'and no figure stands there that may not be the one' );
	}

	/** Two items may share a price in the Item Engine; and one that is worked out is not for a box with one number. */
	public function test_the_item_engines_own_prices_are_safe(): void {
		ZDZ_Item_Engine::save_scheme( array( 'id' => 'both', 'name' => 'Both', 'method' => 'per_unit', 'params' => array( 'rate' => 10 ) ) );
		ZDZ_Item_Engine::save_scheme( array( 'id' => 'by-size', 'name' => 'By size', 'method' => 'per_area', 'params' => array( 'rate' => 4 ) ) );
		foreach ( array( 'a' => 'both', 'b' => 'both', 'c' => 'by-size' ) as $id => $scheme ) {
			ZDZ_Item_Engine::save_item( array( 'id' => $id, 'type' => 'service', 'display_name' => 'Item ' . $id, 'pricing_scheme_id' => $scheme ) );
		}
		$this->ask( '/price', array( 'id' => 'a', 'name' => 'Item a', 'price' => '12' ) );
		$this->assertSame( array( 12.0, 10.0 ), array( self::prices()['Item a'], self::prices()['Item b'] ) );
		$this->assertSame( 409, $this->ask( '/price', array( 'id' => 'c', 'name' => 'Item c', 'price' => '12' ) )->get_status() );
		$this->assertSame( array( 'c' => false ), array_filter( array_column( ZDZ_Setup::prices(), 'plain', 'id' ), static function ( $p ) { return ! $p; } ) );
	}

	public function test_nobody_else_reads_or_writes_any_of_it(): void {
		foreach ( array( 0 => 401, $this->person( 'Sam Hill', 'zdz_sales' ) => 403, $this->person( 'Robin Hale', 'subscriber' ) => 403 ) as $uid => $no ) {
			wp_set_current_user( $uid );
			$this->assertSame( $no, $this->ask( '' )->get_status() );
			foreach ( array( '/business', '/address', '/pay', '/clock', '/logo', '/price', '/price/remove', '/prices' ) as $path ) {
				$this->assertSame( $no, $this->ask( $path, array( 'name' => 'X', 'zone' => 'UTC', 'ways' => array( 'X' ), 'list' => array( array( 'name' => 'X', 'price' => 1 ) ) ) )->get_status(), $path );
			}
			$this->assertNull( ZDZ_Setup::for_js( $uid ) );
		}
		$this->assertSame( array( false, array() ), array( ZDZ_Setup::named(), self::prices() ) );
	}
}
